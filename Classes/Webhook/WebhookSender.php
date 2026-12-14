<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Webhook;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Delivers queued webhook events: POST with the JSON payload, signed after the Standard Webhooks specification
 * (headers webhook-id, webhook-timestamp, webhook-signature "v1,<base64 HMAC-SHA256 of id.timestamp.body>", key =
 * the base64 part of the secret "whsec_…"), so receivers can use the libraries of standardwebhooks.com.
 *
 * Any 2xx is delivered. Otherwise the delivery is retried after 1 min, 5 min, 30 min, 2 h, 6 h, 12 h and 24 h, then it
 * failed (can be sent again from the backend). 410 Gone switches the webhook off. Redirects are not followed.
 */
final readonly class WebhookSender
{
    /** pause before attempt n+1 (seconds) */
    public const BACKOFF = [60, 300, 1800, 7200, 21600, 43200, 86400];
    private const TIMEOUT = 10;
    /** a delivery being sent is claimed for this long (a crashed worker releases it this way) */
    private const CLAIM = 300;

    public function __construct(
        private ConnectionPool $connectionPool,
        private RequestFactory $requestFactory,
        private LoggerInterface $logger,
    ) {}

    /** @return array{delivered: int, retry: int, failed: int} */
    public function sendDue(int $limit = 100): array
    {
        $now = time();
        $qb = $this->connectionPool->getQueryBuilderForTable(WebhookRecorder::DELIVERY_TABLE);
        $qb->getRestrictions()->removeAll();
        $due = $qb->select('uid', 'next_attempt')->from(WebhookRecorder::DELIVERY_TABLE)
            ->where(
                $qb->expr()->eq('status', $qb->createNamedParameter('pending')),
                $qb->expr()->lte('next_attempt', $qb->createNamedParameter($now, Connection::PARAM_INT)),
                $qb->expr()->eq('deleted', 0),
            )
            ->orderBy('next_attempt')->addOrderBy('uid')
            ->setMaxResults($limit)
            ->executeQuery()->fetchAllAssociative();
        $count = ['delivered' => 0, 'retry' => 0, 'failed' => 0];
        $connection = $this->connectionPool->getConnectionForTable(WebhookRecorder::DELIVERY_TABLE);
        foreach ($due as $row) {
            // claim: only the worker that moves next_attempt sends (several cron runs at once)
            $claimed = $connection->update(WebhookRecorder::DELIVERY_TABLE, ['next_attempt' => $now + self::CLAIM], ['uid' => (int)$row['uid'], 'next_attempt' => (int)$row['next_attempt'], 'status' => 'pending']);
            if ($claimed === 1) {
                $count[$this->send((int)$row['uid'])]++;
            }
        }
        return $count;
    }

    /** @return 'delivered'|'retry'|'failed' */
    public function send(int $uid): string
    {
        $connection = $this->connectionPool->getConnectionForTable(WebhookRecorder::DELIVERY_TABLE);
        $delivery = $connection->select(['*'], WebhookRecorder::DELIVERY_TABLE, ['uid' => $uid])->fetchAssociative();
        $webhook = $delivery === false ? false : $this->connectionPool->getConnectionForTable(WebhookRecorder::WEBHOOK_TABLE)
            ->select(['*'], WebhookRecorder::WEBHOOK_TABLE, ['uid' => (int)$delivery['webhook'], 'deleted' => 0])->fetchAssociative();
        if ($delivery === false) {
            return 'failed';
        }
        $attempts = (int)$delivery['attempts'] + 1;
        // counted before the request: a crash during it still uses up the attempt
        $connection->update(WebhookRecorder::DELIVERY_TABLE, ['attempts' => $attempts], ['uid' => $uid]);
        if ($webhook === false || (int)$webhook['hidden'] === 1) {
            return $this->finish($delivery, $webhook ?: null, 'failed', 0, 'webhook deleted or disabled', 0);
        }
        $body = (string)$delivery['payload'];
        $timestamp = time();
        $started = hrtime(true);
        try {
            $response = $this->requestFactory->request((string)$webhook['url'], 'POST', [
                'body' => $body,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'TYPO3-Commerce-Webhooks/1',
                    'webhook-id' => (string)$delivery['event_id'],
                    'webhook-timestamp' => (string)$timestamp,
                    'webhook-signature' => self::signature((string)$webhook['secret'], (string)$delivery['event_id'], $timestamp, $body),
                ],
                'timeout' => self::TIMEOUT,
                'connect_timeout' => 5,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
            $code = $response->getStatusCode();
            $answer = mb_substr((string)$response->getBody(), 0, 1000);
        } catch (\Throwable $e) {
            $code = 0;
            $answer = mb_substr($e->getMessage(), 0, 1000);
        }
        $ms = (int)((hrtime(true) - $started) / 1_000_000);
        if ($code >= 200 && $code < 300) {
            return $this->finish($delivery, $webhook, 'delivered', $code, $answer, $ms);
        }
        if ($code === 410) {
            // the receiver says this endpoint is gone for good
            $this->connectionPool->getConnectionForTable(WebhookRecorder::WEBHOOK_TABLE)->update(WebhookRecorder::WEBHOOK_TABLE, ['hidden' => 1], ['uid' => (int)$webhook['uid']]);
            return $this->finish($delivery, $webhook, 'failed', $code, $answer, $ms);
        }
        return $this->finish($delivery, $webhook, $attempts > count(self::BACKOFF) ? 'failed' : 'retry', $code, $answer, $ms, self::BACKOFF[$attempts - 1] ?? 0);
    }

    /** "v1,<base64>" – Standard Webhooks; the key is the base64 part after "whsec_". */
    public static function signature(string $secret, string $id, int $timestamp, string $body): string
    {
        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);
        return 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key === false ? $secret : $key, true));
    }

    public static function newSecret(): string
    {
        return 'whsec_' . base64_encode(random_bytes(32));
    }

    /** @param 'delivered'|'retry'|'failed' $result */
    private function finish(array $delivery, ?array $webhook, string $result, int $code, string $answer, int $ms, int $pause = 0): string
    {
        $now = time();
        $this->connectionPool->getConnectionForTable(WebhookRecorder::DELIVERY_TABLE)->update(WebhookRecorder::DELIVERY_TABLE, [
            'status' => $result === 'retry' ? 'pending' : $result,
            'next_attempt' => $result === 'retry' ? $now + $pause : 0,
            'delivered_at' => $result === 'delivered' ? $now : 0,
            'response_code' => $code,
            'response_body' => $answer,
            'duration_ms' => $ms,
            'tstamp' => $now,
        ], ['uid' => (int)$delivery['uid']]);
        if ($webhook !== null) {
            $this->connectionPool->getConnectionForTable(WebhookRecorder::WEBHOOK_TABLE)->update(
                WebhookRecorder::WEBHOOK_TABLE,
                $result === 'delivered'
                    ? ['failures' => 0, 'last_success' => $now, 'last_error' => '']
                    : ['failures' => (int)$webhook['failures'] + 1, 'last_error' => mb_substr(date('Y-m-d H:i ') . ($code > 0 ? 'HTTP ' . $code . ': ' : '') . $answer, 0, 1024)],
                ['uid' => (int)$webhook['uid']]
            );
        }
        if ($result === 'failed') {
            $this->logger->warning('Webhook delivery {id} ({event}) failed after {attempts} attempts: {answer}', ['id' => $delivery['event_id'], 'event' => $delivery['event'], 'attempts' => (int)$delivery['attempts'] + 1, 'answer' => $answer]);
        }
        return $result;
    }

    /** Deletes delivered entries older than $days days and failed ones older than three times that. @return int rows */
    public function prune(int $days = 30): int
    {
        $connection = $this->connectionPool->getConnectionForTable(WebhookRecorder::DELIVERY_TABLE);
        return $connection->executeStatement(
            'DELETE FROM ' . WebhookRecorder::DELIVERY_TABLE . ' WHERE (status = ? AND crdate < ?) OR (status = ? AND crdate < ?)',
            ['delivered', time() - $days * 86400, 'failed', time() - 3 * $days * 86400]
        );
    }
}

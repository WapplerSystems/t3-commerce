<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Webhook;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use WapplerSystems\Commerce\Webhook\WebhookRecorder;
use WapplerSystems\Commerce\Webhook\WebhookSender;

/**
 * Webhooks end to end without a network: a Guzzle handler in TYPO3_CONF_VARS answers the requests and keeps them.
 */
final class WebhookTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['wapplersystems/form', 'wapplersystems/commerce'];

    /** @var list<RequestInterface> */
    private static array $requests = [];
    /** @var list<int|\Throwable> status codes (or exceptions) the receiver answers with, in order */
    private static array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/webhooks.csv');
        self::$requests = [];
        self::$answers = [];
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['wsc-test'] = static fn(callable $next) => static function (RequestInterface $request, array $options) {
            self::$requests[] = $request;
            $answer = array_shift(self::$answers) ?? 200;
            return $answer instanceof \Throwable ? new RejectedPromise($answer) : new FulfilledPromise(new Response($answer, [], 'answer ' . $answer));
        };
    }

    private function recorder(): WebhookRecorder
    {
        return $this->get(WebhookRecorder::class);
    }

    private function sender(): WebhookSender
    {
        return $this->get(WebhookSender::class);
    }

    private function deliveries(): array
    {
        return $this->getConnectionPool()->getConnectionForTable(WebhookRecorder::DELIVERY_TABLE)
            ->select(['*'], WebhookRecorder::DELIVERY_TABLE, [], [], ['uid' => 'ASC'])->fetchAllAssociative();
    }

    /** Also disabled ones: Connection::select() would apply the default restrictions. */
    private function webhook(int $uid): array
    {
        $qb = $this->getConnectionPool()->getQueryBuilderForTable(WebhookRecorder::WEBHOOK_TABLE);
        $qb->getRestrictions()->removeAll();
        return $qb->select('*')->from(WebhookRecorder::WEBHOOK_TABLE)->where($qb->expr()->eq('uid', $uid))->executeQuery()->fetchAssociative();
    }

    #[Test]
    public function recordQueuesOnlyForSubscribedActiveWebhooksOfTheStore(): void
    {
        self::assertSame(1, $this->recorder()->record('order.placed', 'main', 'WSC-1', ['x' => 1]), 'store main: webhook 1 (all stores) only');
        self::assertSame(2, $this->recorder()->record('order.placed', 'store-b', 'WSC-2', []), 'store-b: webhook 1 and 2');
        self::assertSame(0, $this->recorder()->record('shipment.created', 'main', 'WSC-1', []), 'nobody subscribed');
        $rows = $this->deliveries();
        self::assertSame([1, 1, 2], array_map('intval', array_column($rows, 'webhook')));
        $payload = json_decode($rows[0]['payload'], true);
        self::assertSame('order.placed', $payload['type']);
        self::assertSame('main', $payload['store']);
        self::assertSame(['x' => 1], $payload['data']);
        self::assertSame($rows[0]['event_id'], $payload['id']);
        self::assertStringStartsWith('evt_', $payload['id']);
    }

    #[Test]
    public function deliveredRequestIsSignedAfterStandardWebhooks(): void
    {
        $this->recorder()->record('order.placed', 'main', 'WSC-1', ['number' => 'WSC-1']);
        self::assertSame(['delivered' => 1, 'retry' => 0, 'failed' => 0], $this->sender()->sendDue());
        self::assertCount(1, self::$requests);
        $request = self::$requests[0];
        $body = (string)$request->getBody();
        self::assertSame('https://erp.example.com/hook', (string)$request->getUri());
        self::assertSame('POST', $request->getMethod());
        self::assertSame(
            WebhookSender::signature('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', $request->getHeaderLine('webhook-id'), (int)$request->getHeaderLine('webhook-timestamp'), $body),
            $request->getHeaderLine('webhook-signature')
        );
        $row = $this->deliveries()[0];
        self::assertSame('delivered', $row['status']);
        self::assertSame(200, (int)$row['response_code']);
        self::assertSame(1, (int)$row['attempts']);
        self::assertGreaterThan(0, (int)$this->webhook(1)['last_success']);
        self::assertSame(['delivered' => 0, 'retry' => 0, 'failed' => 0], $this->sender()->sendDue(), 'never twice');
    }

    #[Test]
    public function failedAttemptIsRetriedWithBackoffAndGivenUpAfterAllAttempts(): void
    {
        $this->recorder()->record('order.placed', 'main', 'WSC-1', []);
        self::$answers = [500];
        $before = time();
        self::assertSame(['delivered' => 0, 'retry' => 1, 'failed' => 0], $this->sender()->sendDue());
        $row = $this->deliveries()[0];
        self::assertSame('pending', $row['status']);
        self::assertGreaterThanOrEqual($before + 60, (int)$row['next_attempt']);
        self::assertSame(1, (int)$this->webhook(1)['failures']);
        self::assertStringContainsString('HTTP 500', $this->webhook(1)['last_error']);
        self::assertSame(['delivered' => 0, 'retry' => 0, 'failed' => 0], $this->sender()->sendDue(), 'not due yet');

        $uid = (int)$row['uid'];
        self::$answers = array_fill(0, 10, new \RuntimeException('connection refused'));
        for ($attempt = 2; $attempt <= count(WebhookSender::BACKOFF) + 1; $attempt++) {
            $result = $this->sender()->send($uid);
        }
        self::assertSame('failed', $result);
        $row = $this->deliveries()[0];
        self::assertSame('failed', $row['status']);
        self::assertSame(count(WebhookSender::BACKOFF) + 1, (int)$row['attempts']);
        self::assertSame('connection refused', $row['response_body']);
        self::assertSame(0, (int)$row['response_code']);
    }

    #[Test]
    public function goneSwitchesTheWebhookOff(): void
    {
        $this->recorder()->record('order.placed', 'main', 'WSC-1', []);
        self::$answers = [410];
        self::assertSame(['delivered' => 0, 'retry' => 0, 'failed' => 1], $this->sender()->sendDue());
        self::assertSame(1, (int)$this->webhook(1)['hidden']);
        self::assertSame(0, $this->recorder()->record('order.placed', 'main', 'WSC-2', []), 'no more events for it');
    }

    #[Test]
    public function deliveryOfADisabledWebhookFailsWithoutRequest(): void
    {
        $this->recorder()->queue(3, 'order.placed', 'main', 'WSC-1', []);
        self::assertSame(['delivered' => 0, 'retry' => 0, 'failed' => 1], $this->sender()->sendDue());
        self::assertSame([], self::$requests);
    }

    #[Test]
    public function pruneRemovesOldDeliveredAndVeryOldFailedEntries(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable(WebhookRecorder::DELIVERY_TABLE);
        foreach ([['delivered', 31], ['delivered', 5], ['failed', 31], ['failed', 91], ['pending', 200]] as [$status, $days]) {
            $connection->insert(WebhookRecorder::DELIVERY_TABLE, ['webhook' => 1, 'status' => $status, 'crdate' => time() - $days * 86400, 'payload' => '{}']);
        }
        self::assertSame(2, $this->sender()->prune(30));
        self::assertSame(['delivered', 'failed', 'pending'], array_column($this->deliveries(), 'status'));
    }

    #[Test]
    public function backendCreatesSecretQueuesTestEventAndSendsAgain(): void
    {
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($this->setUpBackendUser(1));
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([WebhookRecorder::WEBHOOK_TABLE => ['NEW1' => ['pid' => 0, 'title' => 'New', 'url' => 'https://new.example.com/', 'events' => 'order.placed', 'send_test' => 1]]], []);
        $dataHandler->process_datamap();
        self::assertSame([], $dataHandler->errorLog);
        $uid = (int)$dataHandler->substNEWwithIDs['NEW1'];
        $webhook = $this->webhook($uid);
        self::assertMatchesRegularExpression('#^whsec_[A-Za-z0-9+/]{43}=$#', $webhook['secret']);
        self::assertSame(0, (int)$webhook['send_test']);
        $deliveries = $this->deliveries();
        self::assertCount(1, $deliveries);
        self::assertSame('ping', $deliveries[0]['event']);

        // a failed delivery goes back into the queue
        $connection = $this->getConnectionPool()->getConnectionForTable(WebhookRecorder::DELIVERY_TABLE);
        $connection->update(WebhookRecorder::DELIVERY_TABLE, ['status' => 'failed', 'attempts' => 8], ['uid' => (int)$deliveries[0]['uid']]);
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([WebhookRecorder::DELIVERY_TABLE => [(int)$deliveries[0]['uid'] => ['send_again' => 1]]], []);
        $dataHandler->process_datamap();
        $row = $this->deliveries()[0];
        self::assertSame(['pending', 0, 0], [$row['status'], (int)$row['attempts'], (int)$row['send_again']]);

        // only web addresses
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([WebhookRecorder::WEBHOOK_TABLE => [$uid => ['url' => 'file:///etc/passwd']]], []);
        $dataHandler->process_datamap();
        self::assertSame('https://new.example.com/', $this->webhook($uid)['url']);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([WebhookRecorder::WEBHOOK_TABLE => [$uid => ['regenerate' => 1]]], []);
        $dataHandler->process_datamap();
        self::assertNotSame($webhook['secret'], $this->webhook($uid)['secret']);
    }
}

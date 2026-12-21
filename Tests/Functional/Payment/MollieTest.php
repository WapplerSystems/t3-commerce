<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Payment;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use TYPO3\CMS\Core\Http\ServerRequest;
use WapplerSystems\Commerce\Payment\PaymentRequest;
use WapplerSystems\Commerce\Payment\PaymentService;
use WapplerSystems\Commerce\Payment\Provider\MollieProvider;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * MollieProvider against a simulated Mollie API (no network): payment creation, return check, the webhook that only
 * names the payment (payment, refund and chargeback states read from the API, each processed once) and refunds.
 */
final class MollieTest extends CommerceTestCase
{
    private MollieSimulator $api;

    protected function siteSettings(): array
    {
        return ['currency' => 'EUR', 'mollie' => ['apiKey' => 'test_good']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new MollieSimulator();
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = [
            fn(callable $next) => fn(RequestInterface $request, array $options): \GuzzleHttp\Promise\PromiseInterface => \GuzzleHttp\Promise\Create::promiseFor($this->api->handle($request)),
        ];
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_paymentmethod')->insert('tx_wscommerce_domain_model_paymentmethod', [
            'pid' => self::$demo['folder'], 'title' => 'Mollie', 'provider' => MollieProvider::IDENTIFIER, 'sorting' => 1,
        ]);
    }

    private function paymentRequest(array $methods = [], string $amount = '49.9', string $currency = 'EUR'): PaymentRequest
    {
        return new PaymentRequest(['site' => self::SITE], 7, $amount, $currency, 'DEMO-1', 'a@b.c', 'de', 'https://shop/return/x', 'https://shop/cancel/x', 'https://shop/_commerce/payment/webhook/mollie', $methods);
    }

    private function returnRequest(): ServerRequest
    {
        return (new ServerRequest('https://shop/return/x'))->withAttribute('site', $this->site());
    }

    private function hook(string $id): int
    {
        $request = (new ServerRequest(self::BASE . '_commerce/payment/webhook/mollie', 'POST'))
            ->withAttribute('site', $this->site())
            ->withParsedBody(['id' => $id]);
        return $this->get(PaymentService::class)->handleWebhook(MollieProvider::IDENTIFIER, $request);
    }

    /** @return list<array<string, mixed>> */
    private function refunds(int $order): array
    {
        return $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_payment_transaction')
            ->select(['*'], 'tx_wscommerce_payment_transaction', ['order_uid' => $order, 'transaction_type' => 'refund'], [], ['uid' => 'ASC'])->fetchAllAssociative();
    }

    #[Test]
    public function paymentIsCreatedAndCheckedOnReturn(): void
    {
        $provider = $this->get(MollieProvider::class);
        $result = $provider->start($this->paymentRequest());
        self::assertSame('https://www.mollie.com/checkout/select-method/tr_1#', $result->redirectUrl, 'empty fragment: the checkout anchor is not inherited');
        self::assertSame('tr_1', $result->reference);
        $sent = $this->api->requests[0];
        self::assertSame(['POST', '/v2/payments', 'Bearer test_good', 'wsc-order-7'], [$sent['method'], $sent['path'], $sent['auth'], $sent['idempotency']]);
        self::assertSame(['currency' => 'EUR', 'value' => '49.90'], $sent['body']['amount'], 'exact decimals as a string');
        self::assertSame(['DEMO-1', 'https://shop/return/x', 'https://shop/cancel/x', 'https://shop/_commerce/payment/webhook/mollie', 'de_DE'], [
            $sent['body']['description'], $sent['body']['redirectUrl'], $sent['body']['cancelUrl'], $sent['body']['webhookUrl'], $sent['body']['locale'],
        ]);
        self::assertArrayNotHasKey('method', $sent['body'], 'no method: Mollie shows every method of the dashboard');
        self::assertSame(['order_number' => 'DEMO-1', 'transaction' => '7'], $sent['body']['metadata']);

        $provider->start($this->paymentRequest(['ideal']));
        self::assertSame('ideal', $this->api->requests[1]['body']['method'], 'one method skips the selection screen');
        $provider->start($this->paymentRequest(['bancontact', 'eps']));
        self::assertSame(['bancontact', 'eps'], $this->api->requests[2]['body']['method'], 'several limit it');
        $provider->start($this->paymentRequest([], '1000', 'JPY'));
        self::assertSame('1000', $this->api->requests[3]['body']['amount']['value'], 'yen without decimals');

        $transaction = ['reference' => 'tr_1', 'amount' => '49.9000', 'currency' => 'EUR', 'status' => 'pending'];
        self::assertSame('pending', $provider->verify($transaction, $this->returnRequest()), 'still open');
        $this->api->payments['tr_1']['status'] = 'paid';
        self::assertSame('paid', $provider->verify($transaction, $this->returnRequest()));
        self::assertSame('failed', $provider->verify(['amount' => '59.90'] + $transaction, $this->returnRequest()), 'paid another amount');
        $this->api->payments['tr_1']['status'] = 'expired';
        self::assertSame('failed', $provider->verify($transaction, $this->returnRequest()));

        $this->api->payments['tr_1'] = ['status' => 'open', 'method' => 'banktransfer'] + $this->api->payments['tr_1'];
        self::assertTrue($provider->isProcessing($transaction, $this->site()), 'a bank transfer waits for the money');
        $this->api->payments['tr_1']['method'] = 'ideal';
        self::assertFalse($provider->isProcessing($transaction, $this->site()), 'open iDEAL payment: abandoned');

        $this->api->down = true;
        self::assertNull($provider->start($this->paymentRequest())->redirectUrl, 'API refuses: no redirect');
    }

    #[Test]
    public function webhookReadsEveryStateFromTheApi(): void
    {
        $this->frontendRequest('kasse');
        $order = $this->placeOrder(['DEMO-TASSE-01' => 2], 'CH', 'Paket Economy', 'Mollie');
        $uid = (int)$order['uid'];
        $sale = $this->row('tx_wscommerce_payment_transaction', ['order_uid' => $uid, 'transaction_type' => 'sale']);
        self::assertSame('pending', $sale['status']);
        $id = (string)$sale['reference'];
        self::assertArrayHasKey($id, $this->api->payments, 'the order created its Mollie payment');
        $status = fn(): string => (string)$this->row('tx_wscommerce_order', ['uid' => $uid])['payment_status'];

        self::assertSame(200, $this->hook($id), 'still open: nothing to do');
        self::assertSame('pending', $status());

        $this->api->payments[$id]['status'] = 'paid';
        self::assertSame(200, $this->hook($id));
        self::assertSame('paid', $status());
        self::assertSame(200, $this->hook($id), 'Mollie calls again');
        self::assertSame(1, (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_payment_event')->count('*', 'tx_wscommerce_payment_event', ['provider' => 'mollie']), 'the same state once');

        // a refund made in the Mollie dashboard: pending, then refunded – one refund row, updated
        $total = bcadd((string)$order['grand_total'], '0', 2);
        $this->api->payments[$id]['_refunds'] = [['id' => 're_1', 'status' => 'pending', 'amount' => ['currency' => 'EUR', 'value' => '5.00'], 'createdAt' => '2026-12-20T10:00:00+00:00', 'metadata' => null]];
        self::assertSame(200, $this->hook($id));
        self::assertSame([['re_1', 'pending', '5.0000']], array_map(static fn(array $r) => [$r['reference'], $r['status'], $r['amount']], $this->refunds($uid)));
        $this->api->payments[$id]['_refunds'][0]['status'] = 'refunded';
        // and in the same call a chargeback: both states arrive, none is lost
        $this->api->payments[$id]['_chargebacks'] = [['id' => 'chb_1', 'amount' => ['currency' => 'EUR', 'value' => bcsub($total, '5.00', 2)], 'createdAt' => '2026-12-20T11:00:00+00:00', 'reversedAt' => null]];
        self::assertSame(200, $this->hook($id));
        $refunds = $this->refunds($uid);
        self::assertSame(['re_1', 'refunded'], [$refunds[0]['reference'], $refunds[0]['status']]);
        self::assertSame(['chb_1', 'refunded'], [$refunds[1]['reference'], $refunds[1]['status']]);
        self::assertStringContainsString('reversal', (string)json_encode($refunds[1]));
        self::assertSame('refunded', $status(), 'refund + chargeback = everything back');

        self::assertSame(200, $this->hook('tr_unknown'), 'unknown to the account: 200, nothing leaks');
        self::assertSame(200, $this->hook('not-a-payment'), 'not a payment id: ignored');
        $this->api->down = true;
        self::assertSame(400, $this->hook($id), 'API not reachable: Mollie delivers again');
    }

    #[Test]
    public function refundOfTheShop(): void
    {
        $provider = $this->get(MollieProvider::class);
        $this->api->payments['tr_9'] = ['id' => 'tr_9', 'status' => 'paid', 'amount' => ['currency' => 'EUR', 'value' => '49.90']];
        $sale = ['reference' => 'tr_9', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR'];
        self::assertTrue($provider->canRefund(['site' => self::SITE], $sale));
        self::assertFalse($provider->canRefund(['site' => self::SITE], ['status' => 'pending'] + $sale));

        $result = $provider->refund(['site' => self::SITE], $sale, '10.5', 'EUR', 'wsc-refund-42', 'Credit memo GS-1');
        self::assertSame(['pending', 're_1'], [$result->status, $result->reference]);
        $sent = end($this->api->requests);
        self::assertSame(['POST', '/v2/payments/tr_9/refunds', 'wsc-refund-42'], [$sent['method'], $sent['path'], $sent['idempotency']]);
        self::assertSame(['amount' => ['currency' => 'EUR', 'value' => '10.50'], 'description' => 'Credit memo GS-1', 'metadata' => ['request_id' => 'wsc-refund-42']], $sent['body']);

        $this->api->refundError = 'The amount is higher than the amount that is refundable';
        $failed = $provider->refund(['site' => self::SITE], $sale, '100', 'EUR', 'wsc-refund-43', '');
        self::assertSame('failed', $failed->status);
        self::assertStringContainsString('higher than the amount', $failed->message);
    }
}

/** The part of the Mollie API the provider uses, in memory. */
final class MollieSimulator
{
    /** @var array<string, array<string, mixed>> payments by id; _refunds / _chargebacks are embedded on request */
    public array $payments = [];
    /** @var list<array{method: string, path: string, auth: string, idempotency: string, body: mixed}> */
    public array $requests = [];
    public bool $down = false;
    public string $refundError = '';
    private int $refundCount = 0;

    public function handle(RequestInterface $request): Response
    {
        $path = $request->getUri()->getPath();
        $body = json_decode((string)$request->getBody(), true);
        $this->requests[] = ['method' => $request->getMethod(), 'path' => $path, 'auth' => $request->getHeaderLine('Authorization'), 'idempotency' => $request->getHeaderLine('Idempotency-Key'), 'body' => $body];
        if ($this->down) {
            return self::json(503, ['status' => 503, 'title' => 'Service Unavailable', 'detail' => 'down']);
        }
        if ($request->getHeaderLine('Authorization') !== 'Bearer test_good') {
            return self::json(401, ['status' => 401, 'title' => 'Unauthorized Request', 'detail' => 'Missing authentication, or failed to authenticate']);
        }
        if ($request->getMethod() === 'POST' && $path === '/v2/payments') {
            $id = 'tr_' . (count($this->payments) + 1);
            $this->payments[$id] = ['resource' => 'payment', 'id' => $id, 'status' => 'open', 'amount' => $body['amount'], 'method' => is_string($body['method'] ?? null) ? $body['method'] : null, 'metadata' => $body['metadata'] ?? null];
            return self::json(201, $this->payments[$id] + ['_links' => ['checkout' => ['href' => 'https://www.mollie.com/checkout/select-method/' . $id, 'type' => 'text/html']]]);
        }
        if (preg_match('#^/v2/payments/(tr_\w+)/refunds$#', $path, $m) && $request->getMethod() === 'POST') {
            if ($this->refundError !== '') {
                return self::json(422, ['status' => 422, 'title' => 'Unprocessable Entity', 'detail' => $this->refundError, 'field' => 'amount']);
            }
            return self::json(201, ['resource' => 'refund', 'id' => 're_' . ++$this->refundCount, 'status' => 'queued', 'amount' => $body['amount'], 'paymentId' => $m[1], 'metadata' => $body['metadata'] ?? null]);
        }
        if (preg_match('#^/v2/payments/(tr_\w+)$#', $path, $m) && $request->getMethod() === 'GET') {
            $payment = $this->payments[$m[1]] ?? null;
            if ($payment === null) {
                return self::json(404, ['status' => 404, 'title' => 'Not Found', 'detail' => 'No payment exists with token ' . $m[1] . '.']);
            }
            parse_str($request->getUri()->getQuery(), $query);
            $embed = explode(',', (string)($query['embed'] ?? ''));
            $embedded = array_filter([
                'refunds' => in_array('refunds', $embed, true) ? ($payment['_refunds'] ?? null) : null,
                'chargebacks' => in_array('chargebacks', $embed, true) ? ($payment['_chargebacks'] ?? null) : null,
            ]);
            unset($payment['_refunds'], $payment['_chargebacks']);
            return self::json(200, $payment + ($embedded !== [] ? ['_embedded' => $embedded] : []));
        }
        return self::json(404, ['status' => 404, 'title' => 'Not Found', 'detail' => 'unknown endpoint ' . $path]);
    }

    private static function json(int $status, array $data): Response
    {
        return new Response($status, ['Content-Type' => 'application/hal+json'], json_encode($data));
    }
}

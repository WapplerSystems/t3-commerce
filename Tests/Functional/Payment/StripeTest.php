<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Payment;

use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Payment\PaymentRequest;
use WapplerSystems\Commerce\Payment\Provider\StripeProvider;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * StripeProvider against a simulated Stripe API (no network): checkout session, return check, webhook signatures,
 * refunds and the refund/dispute webhooks.
 */
final class StripeTest extends CommerceTestCase
{
    private StripeSimulator $api;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new StripeSimulator();
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = [
            fn(callable $next) => function (\Psr\Http\Message\RequestInterface $request, array $options): \GuzzleHttp\Promise\PromiseInterface {
                return \GuzzleHttp\Promise\Create::promiseFor($this->api->handle($request));
            }
        ];
    }

    private function siteWithStripe(array $stripe): Site
    {
        $real = $this->site();
        $settings = $real->getSettings()->getAll();
        $settings['commerce']['stripe'] = $stripe;
        return new Site($real->getIdentifier(), $real->getRootPageId(), $real->getConfiguration(), SiteSettings::createFromSettingsTree($settings));
    }

    private function providerForSite(Site $site): StripeProvider
    {
        $finder = new readonly class($site) extends SiteFinder {
            public function __construct(private Site $site) {}
            public function getSiteByIdentifier(string $identifier): Site
            {
                return $this->site;
            }
        };
        return new StripeProvider($this->get(RequestFactory::class), $finder, new NullLogger());
    }

    private function paymentRequest(string $amount, string $currency = 'EUR', int $tx = 7): PaymentRequest
    {
        return new PaymentRequest(['site' => 'main'], $tx, $amount, $currency, 'DEMO-1', 'a@b.c', 'de', 'https://shop/return/x', 'https://shop/cancel/x', 'https://shop/webhook/stripe');
    }

    private function configured(): StripeProvider
    {
        return $this->providerForSite($this->siteWithStripe(['secretKey' => 'sk_test_good', 'webhookSecret' => 'whsec_1']));
    }

    /** A webhook call signed like Stripe does (or not). */
    private function hook(array $event, string $secret = 'whsec_1', ?int $time = null): ServerRequest
    {
        $body = json_encode($event);
        $time ??= time();
        return (new ServerRequest('https://shop/_commerce/payment/webhook/stripe', 'POST'))
            ->withAttribute('site', $this->siteWithStripe(['secretKey' => 'sk_test_good', 'webhookSecret' => 'whsec_1']))
            ->withHeader('Stripe-Signature', 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, $secret))
            ->withBody((new StreamFactory())->createStream($body));
    }

    private function transaction(string $reference, string $amount = '49.90', string $currency = 'EUR'): array
    {
        return ['reference' => $reference, 'amount' => $amount, 'currency' => $currency, 'status' => 'paid'];
    }

    private function returnRequest(): ServerRequest
    {
        return (new ServerRequest('https://shop/return/x'))->withAttribute('site', $this->siteWithStripe(['secretKey' => 'sk_test_good']));
    }

    #[Test]
    public function checkoutSessionAndReturnCheck(): void
    {
        $p = $this->configured();
        $r = $p->start($this->paymentRequest('49.90'));
        self::assertSame(['pending', 'https://checkout.stripe.com/c/pay/cs_test_0#', 'cs_test_0'], [$r->paymentStatus, $r->redirectUrl, $r->reference], 'redirect to the hosted page, session id = reference');
        $sent = $this->api->sessions['cs_test_0']['body'];
        self::assertSame(['payment', '4990', 'eur', 'DEMO-1', 'https://shop/return/x', 'https://shop/cancel/x', 'a@b.c', 'de', '7'], [
            $sent['mode'], $sent['line_items'][0]['price_data']['unit_amount'], $sent['line_items'][0]['price_data']['currency'],
            $sent['line_items'][0]['price_data']['product_data']['name'], $sent['success_url'], $sent['cancel_url'],
            $sent['customer_email'], $sent['locale'], $sent['payment_intent_data']['metadata']['transaction'],
        ], 'order total in cents as one line, URLs, e-mail, language, transaction in the payment intent metadata');
        self::assertArrayNotHasKey('allowed_payment_method_types', $sent, 'no limit → Stripe shows what the Dashboard enables');
        self::assertSame(['Bearer sk_test_good', 'wsc-order-7'], [$this->api->sessions['cs_test_0']['auth'], $this->api->sessions['cs_test_0']['idempotency']], 'secret key as bearer, idempotent per transaction');

        self::assertSame('pending', $p->verify($this->transaction('cs_test_0'), $this->returnRequest()), 'open session → pending');
        self::assertFalse($p->isProcessing($this->transaction('cs_test_0'), $this->siteWithStripe(['secretKey' => 'sk_test_good'])), 'open session = customer has not paid → may expire');
        $this->api->sessions['cs_test_0']['status'] = 'complete';
        self::assertSame('pending', $p->verify($this->transaction('cs_test_0'), $this->returnRequest()), 'complete but unpaid (SEPA debit) → pending');
        $stripeSite = $this->siteWithStripe(['secretKey' => 'sk_test_good']);
        self::assertTrue($p->isProcessing($this->transaction('cs_test_0'), $stripeSite), 'complete but unpaid → on its way, must not expire');
        $this->api->sessions['cs_test_0']['payment_status'] = 'paid';
        self::assertSame('paid', $p->verify($this->transaction('cs_test_0'), $this->returnRequest()), 'complete and paid → paid');
        self::assertSame('failed', $p->verify($this->transaction('cs_test_0', '50.00'), $this->returnRequest()), 'other amount than the transaction → failed');
        self::assertSame('failed', $p->verify($this->transaction('cs_test_0', '49.90', 'CHF'), $this->returnRequest()), 'other currency → failed');
        $this->api->sessions['cs_test_0']['status'] = 'expired';
        self::assertSame('failed', $p->verify($this->transaction('cs_test_0'), $this->returnRequest()), 'expired session → failed');

        $r = $p->start($this->paymentRequest('1500', 'JPY', 8));
        self::assertSame('1500', $this->api->sessions[$r->reference]['body']['line_items'][0]['price_data']['unit_amount'], 'zero-decimal currency is not multiplied');

        $this->api->sessions = [];
        $this->api->failSession = true;
        $r = $p->start($this->paymentRequest('10.00'));
        self::assertSame('failed', $r->paymentStatus, 'refused by Stripe → failed, no redirect');
        self::assertStringContainsString('Invalid API Key', $r->message);

        // a shop payment method "Wero" limits the hosted page to that Stripe method
        $request = $this->paymentRequest('10.00', 'EUR', 9);
        $wero = new PaymentRequest($request->order, $request->transactionUid, $request->amount, $request->currency, $request->orderNumber, $request->email, $request->language, $request->returnUrl, $request->cancelUrl, $request->webhookUrl, ['wero']);
        $this->api->failSession = false;
        $r = $p->start($wero);
        self::assertSame(['wero'], $this->api->sessions[$r->reference]['body']['allowed_payment_method_types'], 'payment method limited to Wero');

        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_paymentmethod');
        $connection->insert('tx_wscommerce_domain_model_paymentmethod', ['pid' => 1, 'title' => 'Wero', 'provider' => 'stripe', 'provider_methods' => ' Wero, card ,wero,bad-name', 'hidden' => 1]);
        $uid = (int)$connection->lastInsertId();
        $methods = $this->get(\WapplerSystems\Commerce\Payment\PaymentMethodRepository::class);
        self::assertSame(['wero', 'card'], $methods->providerMethods($uid), 'trimmed, lower-cased, unique, invalid names dropped – also for a method hidden after the order');
        self::assertSame([], $methods->providerMethods(0), 'order without payment method → no limit');

        $unconfigured = $this->providerForSite($this->siteWithStripe([]));
        self::assertSame('failed', $unconfigured->start($this->paymentRequest('10.00'))->paymentStatus, 'without secret key → failed');
    }

    #[Test]
    public function webhookSignatureAndPaymentEvents(): void
    {
        $p = $this->configured();
        $session = fn(string $type, array $object) => ['id' => 'evt_' . $type, 'type' => $type, 'data' => ['object' => $object + ['id' => 'cs_test_5', 'object' => 'checkout.session']]];

        $n = $p->parseWebhook($this->hook($session('checkout.session.completed', ['payment_status' => 'paid'])));
        self::assertSame(['evt_checkout.session.completed', 'cs_test_5', 'paid'], [$n?->eventId, $n?->reference, $n?->status], 'completed and paid → paid');
        self::assertSame('pending', $p->parseWebhook($this->hook($session('checkout.session.completed', ['payment_status' => 'unpaid'])))?->status, 'completed, delayed method → pending');
        self::assertSame('paid', $p->parseWebhook($this->hook($session('checkout.session.async_payment_succeeded', [])))?->status, 'SEPA debit succeeded → paid');
        self::assertSame('failed', $p->parseWebhook($this->hook($session('checkout.session.async_payment_failed', [])))?->status, 'SEPA debit failed → failed');
        self::assertSame('failed', $p->parseWebhook($this->hook($session('checkout.session.expired', [])))?->status, 'session expired → failed');
        self::assertNull($p->parseWebhook($this->hook(['id' => 'evt_x', 'type' => 'customer.created', 'data' => ['object' => ['id' => 'cus_1']]])), 'other events ignored');

        foreach (['wrong secret' => $this->hook($session('checkout.session.completed', ['payment_status' => 'paid']), 'whsec_other'), 'too old' => $this->hook($session('checkout.session.completed', ['payment_status' => 'paid']), 'whsec_1', time() - 600)] as $case => $request) {
            $e = null;
            try {
                $p->parseWebhook($request);
            } catch (\RuntimeException $ex) {
                $e = $ex->getMessage();
            }
            self::assertSame('Stripe webhook signature not verified', $e, 'refused: ' . $case);
        }
        $tampered = $this->hook($session('checkout.session.completed', ['payment_status' => 'unpaid']));
        $tampered = $tampered->withBody((new StreamFactory())->createStream(str_replace('unpaid', 'paid', (string)$tampered->getBody())));
        $e = null;
        try {
            $p->parseWebhook($tampered);
        } catch (\RuntimeException $ex) {
            $e = $ex->getMessage();
        }
        self::assertSame('Stripe webhook signature not verified', $e, 'refused: body changed after signing');

        $body = '{"id":"evt_1"}';
        $t = 1700000000;
        $good = hash_hmac('sha256', $t . '.' . $body, 'whsec_1');
        self::assertTrue(StripeProvider::signatureValid($body, "t=$t,v1=deadbeef,v1=$good", 'whsec_1', $t + 10), 'any of several v1 signatures (secret rolled) is enough');
        self::assertFalse(StripeProvider::signatureValid($body, "t=$t,v0=$good", 'whsec_1', $t), 'only v1 counts');

        $noSecret = $this->providerForSite($this->siteWithStripe(['secretKey' => 'sk_test_good']));
        $e = null;
        try {
            $noSecret->parseWebhook($this->hook($session('checkout.session.completed', ['payment_status' => 'paid']))->withAttribute('site', $this->siteWithStripe(['secretKey' => 'sk_test_good'])));
        } catch (\RuntimeException $ex) {
            $e = $ex->getMessage();
        }
        self::assertStringContainsString('webhookSecret', (string)$e, 'without signing secret every webhook is refused');
    }

    #[Test]
    public function refundsAndRefundWebhooks(): void
    {
        $p = $this->configured();
        $r = $p->start($this->paymentRequest('49.90'));
        $this->api->sessions[$r->reference]['status'] = 'complete';
        $this->api->sessions[$r->reference]['payment_status'] = 'paid';
        $this->api->sessions[$r->reference]['payment_intent'] = 'pi_1';
        $order = ['site' => 'main'];
        $tx = $this->transaction($r->reference);

        self::assertTrue($p->canRefund($order, $tx), 'paid Stripe session can be refunded');
        self::assertFalse($p->canRefund($order, ['status' => 'paid', 'reference' => 'PP-123']), 'not a checkout session → no');

        $result = $p->refund($order, $tx, '10.00', 'EUR', 'wsc-refund-3', 'Gutschrift GS-1');
        self::assertSame(['refunded', 're_0'], [$result->status, $result->reference], 'refund of 10.00 succeeded');
        $sent = $this->api->refunds['wsc-refund-3']['body'];
        self::assertSame(['pi_1', '1000', 'wsc-refund-3', 'Gutschrift GS-1'], [$sent['payment_intent'], $sent['amount'], $sent['metadata']['request_id'], $sent['metadata']['note']], 'payment intent of the session, cents, request id in the metadata');
        $again = $p->refund($order, $tx, '10.00', 'EUR', 'wsc-refund-3', 'Gutschrift GS-1');
        self::assertSame(['re_0', 1], [$again->reference, count($this->api->refunds)], 'same request id → same refund, no money moved twice');

        $this->api->refundStatus = 'pending';
        self::assertSame('pending', $p->refund($order, $tx, '5.00', 'EUR', 'wsc-refund-4', '')->status, 'pending refund');
        self::assertSame('failed', $p->refund($order, $tx, '100.00', 'EUR', 'wsc-refund-5', '')->status, 'more than paid → refused → failed');

        $refundEvent = fn(string $type, array $refund) => ['id' => 'evt_' . $refund['id'], 'type' => $type, 'data' => ['object' => $refund + ['object' => 'refund', 'payment_intent' => 'pi_1', 'currency' => 'eur', 'created' => 1700000000]]];

        $n = $p->parseWebhook($this->hook($refundEvent('refund.created', ['id' => 're_0', 'status' => 'succeeded', 'amount' => 1000, 'metadata' => ['request_id' => 'wsc-refund-3']])));
        self::assertSame([$r->reference, 're_0', 'refunded', '10.00', 'EUR', true, false, 1700000000], [
            $n?->reference, $n?->refund?->reference, $n?->refund?->status, $n?->refund?->amount, $n?->refund?->currency,
            $n?->refund?->startedByShop(), $n?->refund?->reversal, $n?->refund?->createdAt,
        ], 'refund webhook names the sale (session found by payment intent) and the shop as starter');

        $n = $p->parseWebhook($this->hook($refundEvent('refund.updated', ['id' => 're_9', 'status' => 'succeeded', 'amount' => 2000, 'metadata' => []])));
        self::assertSame(['refunded', '20.00', false], [$n?->refund?->status, $n?->refund?->amount, $n?->refund?->startedByShop()], 'refund made in the dashboard: no request id');
        self::assertSame('pending', $p->parseWebhook($this->hook($refundEvent('charge.refund.updated', ['id' => 're_8', 'status' => 'pending', 'amount' => 100, 'metadata' => []])))?->refund?->status, 'older event name, pending');
        self::assertSame('failed', $p->parseWebhook($this->hook($refundEvent('refund.failed', ['id' => 're_7', 'status' => 'failed', 'amount' => 100, 'metadata' => []])))?->refund?->status, 'failed refund');

        $n = $p->parseWebhook($this->hook(['id' => 'evt_dp', 'type' => 'charge.dispute.created', 'data' => ['object' => ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_1', 'amount' => 4990, 'currency' => 'eur', 'created' => 1700000100, 'metadata' => ['request_id' => 'wsc-refund-x']]]]));
        self::assertSame([$r->reference, 'dp_1', 'refunded', '49.90', true, false], [$n?->reference, $n?->refund?->reference, $n?->refund?->status, $n?->refund?->amount, $n?->refund?->reversal, $n?->refund?->startedByShop()], 'dispute → reversal of the full amount, never "started by the shop"');

        self::assertNull($p->parseWebhook($this->hook($refundEvent('refund.created', ['id' => 're_6', 'status' => 'succeeded', 'amount' => 100, 'metadata' => [], 'payment_intent' => 'pi_unknown']))), 'payment of no session of ours → ignored (logged)');
    }
}

/** Minimal Stripe API: checkout sessions, session lookup by payment intent, refunds with idempotency keys. */
final class StripeSimulator
{
    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];
    /** @var array<string, array<string, mixed>> keyed by idempotency key */
    public array $refunds = [];
    public string $refundStatus = 'succeeded';
    public bool $failSession = false;

    public function handle(\Psr\Http\Message\RequestInterface $r): \Psr\Http\Message\ResponseInterface
    {
        $path = $r->getUri()->getPath();
        $method = $r->getMethod();
        $json = fn(int $s, array $d) => new \TYPO3\CMS\Core\Http\Response((new \TYPO3\CMS\Core\Http\StreamFactory())->createStream(json_encode($d)), $s);
        parse_str((string)$r->getBody(), $body);
        if ($path === '/v1/checkout/sessions' && $method === 'POST') {
            if ($this->failSession || $r->getHeaderLine('Authorization') !== 'Bearer sk_test_good') {
                return $json(401, ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided']]);
            }
            $id = 'cs_test_' . count($this->sessions);
            $this->sessions[$id] = [
                'body' => $body, 'auth' => $r->getHeaderLine('Authorization'), 'idempotency' => $r->getHeaderLine('Idempotency-Key'),
                'status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null,
                'amount_total' => (int)$body['line_items'][0]['price_data']['unit_amount'], 'currency' => $body['line_items'][0]['price_data']['currency'],
            ];
            return $json(200, ['id' => $id, 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/' . $id]);
        }
        if ($path === '/v1/checkout/sessions' && $method === 'GET') {
            parse_str($r->getUri()->getQuery(), $query);
            $found = array_keys(array_filter($this->sessions, fn($s) => $s['payment_intent'] === ($query['payment_intent'] ?? '')));
            return $json(200, ['object' => 'list', 'data' => array_map(fn($id) => ['id' => $id], array_slice($found, 0, 1))]);
        }
        if (preg_match('#^/v1/checkout/sessions/(cs_[^/]+)$#', $path, $m)) {
            $s = $this->sessions[$m[1]] ?? null;
            return $s === null
                ? $json(404, ['error' => ['message' => 'No such checkout.session']])
                : $json(200, ['id' => $m[1], 'status' => $s['status'], 'payment_status' => $s['payment_status'], 'payment_intent' => $s['payment_intent'], 'amount_total' => $s['amount_total'], 'currency' => $s['currency']]);
        }
        if ($path === '/v1/refunds' && $method === 'POST') {
            $key = $r->getHeaderLine('Idempotency-Key');
            if (isset($this->refunds[$key])) {
                return $json(200, $this->refunds[$key]['answer']);
            }
            $paid = 0;
            foreach ($this->sessions as $s) {
                $paid = $s['payment_intent'] === $body['payment_intent'] ? $s['amount_total'] : $paid;
            }
            $done = array_sum(array_map(fn($x) => (int)$x['body']['amount'], $this->refunds));
            if ($paid === 0 || (int)$body['amount'] + $done > $paid) {
                return $json(400, ['error' => ['type' => 'invalid_request_error', 'code' => 'amount_too_large', 'message' => 'Refund amount is greater than unrefunded amount on charge']]);
            }
            $answer = ['id' => 're_' . count($this->refunds), 'object' => 'refund', 'status' => $this->refundStatus, 'amount' => (int)$body['amount']];
            $this->refunds[$key] = ['body' => $body, 'answer' => $answer];
            return $json(200, $answer);
        }
        return $json(404, ['error' => ['message' => 'Unrecognized request URL']]);
    }
}

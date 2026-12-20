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
use WapplerSystems\Commerce\Payment\Provider\PaypalProvider;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * PaypalProvider against a simulated PayPal REST API (no network): order creation, capture, webhook
 * signature verification, refunds and configuration/live host handling.
 */
final class PayPalTest extends CommerceTestCase
{
    private PayPalSimulator $api;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new PayPalSimulator();
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = [
            fn(callable $next) => function (\Psr\Http\Message\RequestInterface $request, array $options): \GuzzleHttp\Promise\PromiseInterface {
                return \GuzzleHttp\Promise\Create::promiseFor($this->api->handle($request));
            }
        ];
    }

    private function siteWithPaypal(array $paypal): Site
    {
        $real = $this->site();
        $settings = $real->getSettings()->getAll();
        $settings['commerce']['paypal'] = $paypal;
        return new Site(
            $real->getIdentifier(),
            $real->getRootPageId(),
            $real->getConfiguration(),
            SiteSettings::createFromSettingsTree($settings)
        );
    }

    private function providerForSite(Site $site): PaypalProvider
    {
        // SiteFinder is a readonly class in v14: the stand-in returning the site with other PayPal settings is too
        $finder = new readonly class($site) extends SiteFinder {
            public function __construct(private Site $site) {}
            public function getSiteByIdentifier(string $identifier): Site
            {
                return $this->site;
            }
        };
        return new PaypalProvider($this->get(RequestFactory::class), $finder, new NullLogger());
    }

    private function paymentRequest(string $amount, string $currency = 'CHF', int $tx = 7): PaymentRequest
    {
        return new PaymentRequest(
            ['site' => 'main'],
            $tx,
            $amount,
            $currency,
            'DEMO-1',
            'a@b.c',
            'de',
            'https://shop/return/x',
            'https://shop/cancel/x',
            'https://shop/webhook/paypal'
        );
    }

    #[Test]
    public function paymentStartAndVerifyStates(): void
    {
        $site = $this->siteWithPaypal(['clientId' => 'cid', 'secret' => 'good', 'sandbox' => true, 'webhookId' => 'WH1', 'brandName' => 'Demo']);
        $p = $this->providerForSite($site);

        $r = $p->start($this->paymentRequest('49.90'));
        self::assertSame(
            ['https://www.sandbox.paypal.com/checkoutnow?token=PP0#', 'PP0', 'pending'],
            [$r->redirectUrl, $r->reference, $r->paymentStatus],
            'start: redirect to payer-action (empty fragment: the checkout form anchor must not follow), reference = PayPal order id'
        );

        $body = $this->api->orders['PP0']['body'];
        self::assertSame(
            ['CAPTURE', ['currency_code' => 'CHF', 'value' => '49.90'], 'DEMO-1-7', 'https://shop/return/x', 'de-DE', 'NO_SHIPPING'],
            [
                $body['intent'],
                $body['purchase_units'][0]['amount'],
                $body['purchase_units'][0]['invoice_id'],
                $body['payment_source']['paypal']['experience_context']['return_url'],
                $body['payment_source']['paypal']['experience_context']['locale'],
                $body['payment_source']['paypal']['experience_context']['shipping_preference'],
            ],
            'order body: capture, amount, invoice id, urls, locale, no shipping'
        );

        self::assertSame(
            ['wsc-order-7', true],
            [$this->api->calls[1][2], $this->api->calls[1][3]],
            'idempotency key on create, sandbox host'
        );

        $siteReq = (new ServerRequest('https://shop/return/x'))->withAttribute('site', $site);
        self::assertSame('pending', $p->verify(['reference' => 'PP0', 'amount' => '49.9000', 'currency' => 'CHF'], $siteReq), 'not approved yet → pending');

        $this->api->orders['PP0']['status'] = 'APPROVED';
        self::assertSame('paid', $p->verify(['reference' => 'PP0', 'amount' => '49.9000', 'currency' => 'CHF'], $siteReq), 'approved → captured → paid');

        $captureCalls = array_values(array_filter($this->api->calls, fn($c) => str_ends_with($c[1], '/capture')));
        self::assertSame('wsc-capture-PP0', $captureCalls[0][2], 'capture with idempotency key');

        self::assertSame('paid', $p->verify(['reference' => 'PP0', 'amount' => '49.9000', 'currency' => 'CHF'], $siteReq), 'completed order checked again: still paid');

        $p->start($this->paymentRequest('10.00'));
        $this->api->orders['PP1']['status'] = 'APPROVED';
        $this->api->orders['PP1']['captureOverride'] = ['value' => '1.00', 'currency_code' => 'CHF'];
        self::assertSame('failed', $p->verify(['reference' => 'PP1', 'amount' => '10.0000', 'currency' => 'CHF'], $siteReq), 'captured amount differs → failed');

        $p->start($this->paymentRequest('5.00'));
        $this->api->orders['PP2']['status'] = 'VOIDED';
        self::assertSame('failed', $p->verify(['reference' => 'PP2', 'amount' => '5.0000', 'currency' => 'CHF'], $siteReq), 'voided → failed');

        $p->start($this->paymentRequest('5.00'));
        $this->api->orders['PP3']['status'] = 'APPROVED';
        $this->api->alreadyCaptured = true;
        self::assertSame('paid', $p->verify(['reference' => 'PP3', 'amount' => '5.0000', 'currency' => 'CHF'], $siteReq), 'capture answered "already captured" (parallel webhook) → reads state → paid');

        $this->api->alreadyCaptured = false;
        $p->start($this->paymentRequest('5.00'));
        $this->api->orders['PP4']['status'] = 'APPROVED';
        $this->api->orders['PP4']['captureStatus'] = 'PENDING';
        self::assertSame('pending', $p->verify(['reference' => 'PP4', 'amount' => '5.0000', 'currency' => 'CHF'], $siteReq), 'capture pending (e-check) → pending');

        $p->start($this->paymentRequest('1200.00', 'JPY'));
        self::assertSame('1200', $this->api->orders['PP5']['amount']['value'], 'JPY without decimals');

        // a payment method standing for a local method PayPal processes: that payment source instead of the PayPal login
        $billing = ['site' => 'main', 'billing_first_name' => 'Anna', 'billing_last_name' => 'Huber', 'billing_company' => '', 'billing_country' => 'at'];
        $eps = new PaymentRequest($billing, 20, '25.80', 'EUR', 'DEMO-2', 'a@b.c', 'de', 'https://shop/return/y', 'https://shop/cancel/y', 'https://shop/webhook/paypal', ['eps']);
        $r = $p->start($eps);
        $body = $this->api->orders[$r->reference]['body'];
        self::assertSame(['eps'], array_keys($body['payment_source']), 'eps as payment source, no PayPal login');
        self::assertSame(['Anna Huber', 'AT', 'https://shop/return/y', 'https://shop/cancel/y', 'ORDER_COMPLETE_ON_PAYMENT_APPROVAL'], [
            $body['payment_source']['eps']['name'], $body['payment_source']['eps']['country_code'],
            $body['payment_source']['eps']['experience_context']['return_url'], $body['payment_source']['eps']['experience_context']['cancel_url'],
            $body['processing_instruction'],
        ], 'account holder and country from the billing address, return URLs, PayPal completes the order on approval');
        self::assertArrayNotHasKey('email', $body['payment_source']['eps'], 'e-mail only where the method needs it');
        self::assertArrayNotHasKey('shipping_preference', $body['payment_source']['eps']['experience_context'], 'PayPal-wallet options stay out');

        $blik = new PaymentRequest(['site' => 'main', 'billing_first_name' => '', 'billing_last_name' => '', 'billing_company' => 'Firma Sp. z o.o.', 'billing_country' => 'PL'], 21, '100.00', 'PLN', 'DEMO-3', 'k@b.c', 'pl', 'https://shop/return/z', 'https://shop/cancel/z', 'https://shop/webhook/paypal', ['blik']);
        $r = $p->start($blik);
        self::assertSame(['Firma Sp. z o.o.', 'k@b.c'], [$this->api->orders[$r->reference]['body']['payment_source']['blik']['name'], $this->api->orders[$r->reference]['body']['payment_source']['blik']['email']], 'company as holder without a name; BLIK gets the e-mail');

        // completed by PayPal on approval: the return check reads COMPLETED without a capture call
        $this->api->orders[$r->reference]['status'] = 'COMPLETED';
        $this->api->orders[$r->reference]['capture'] = ['value' => '100.00', 'currency_code' => 'PLN'];
        $captures = count(array_filter($this->api->calls, fn($c) => str_ends_with($c[1], '/capture')));
        self::assertSame('paid', $p->verify(['reference' => $r->reference, 'amount' => '100.0000', 'currency' => 'PLN'], $siteReq), 'completed on approval → paid');
        self::assertSame($captures, count(array_filter($this->api->calls, fn($c) => str_ends_with($c[1], '/capture'))), 'no capture for an order PayPal completed itself');

        $r = $p->start(new PaymentRequest($billing, 22, '5.00', 'EUR', 'DEMO-4', 'a@b.c', 'de', 'https://shop/return/w', 'https://shop/cancel/w', 'https://shop/webhook/paypal', ['card']));
        self::assertSame(['paypal'], array_keys($this->api->orders[$r->reference]['body']['payment_source']), 'a name PayPal does not process here → the normal PayPal checkout');

        $oauthCalls = count(array_filter($this->api->calls, fn($c) => $c[1] === '/v1/oauth2/token'));
        self::assertSame(1, $oauthCalls, 'token reused: one oauth call for all requests of the provider');
    }

    #[Test]
    public function webhookHandling(): void
    {
        $site = $this->siteWithPaypal(['clientId' => 'cid', 'secret' => 'good', 'sandbox' => true, 'webhookId' => 'WH1', 'brandName' => 'Demo']);
        $p = $this->providerForSite($site);

        // the simulator only verifies an event that comes back exactly as it was sent (as PayPal does)
        $hook = function (array|string $event) use ($site): ServerRequest {
            $this->api->signedBody = is_string($event) ? $event : json_encode($event);
            return (new ServerRequest('https://shop/_commerce/payment/webhook/paypal', 'POST'))
                ->withAttribute('site', $site)
                ->withHeader('PAYPAL-TRANSMISSION-ID', 't1')
                ->withBody((new StreamFactory())->createStream($this->api->signedBody));
        };

        $n = $p->parseWebhook($hook(['id' => 'WH-EV-1', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'resource' => ['id' => 'CAP1', 'supplementary_data' => ['related_ids' => ['order_id' => 'PP0']]]]));
        self::assertSame(['WH-EV-1', 'PP0', 'paid'], [$n?->eventId, $n?->reference, $n?->status], 'webhook capture completed → paid for the PayPal order');

        $n = $p->parseWebhook($hook(['id' => 'WH-EV-2', 'event_type' => 'PAYMENT.CAPTURE.DENIED', 'resource' => ['supplementary_data' => ['related_ids' => ['order_id' => 'PP0']]]]));
        self::assertSame('failed', $n?->status, 'webhook capture denied → failed');

        // Seed dummy orders so the next created order gets the id PP6 (as in the original flow).
        for ($i = 0; $i < 6; $i++) {
            $this->api->orders['PP' . $i] = [
                'status' => 'VOIDED',
                'amount' => ['value' => '0.00', 'currency_code' => 'CHF'],
                'capture' => ['value' => '0.00', 'currency_code' => 'CHF'],
            ];
        }
        $p->start($this->paymentRequest('8.00'));
        $this->api->orders['PP6']['status'] = 'APPROVED';
        // as PayPal sends it: with an empty object, which a decode/encode round trip turns into []
        $n = $p->parseWebhook($hook('{"id":"WH-EV-3","event_type":"CHECKOUT.ORDER.APPROVED","resource":{"id":"PP6","purchase_units":[{"amount":{"currency_code":"CHF","value":"8.00","breakdown":{}}}]}}'));
        self::assertSame(['PP6', 'paid', 'COMPLETED'], [$n?->reference, $n?->status, $this->api->orders['PP6']['status']], 'webhook order approved (customer did not return) → captured → paid');

        self::assertSame(null, $p->parseWebhook($hook(['id' => 'X', 'event_type' => 'BILLING.SUBSCRIPTION.CREATED', 'resource' => []])), 'other events ignored');

        $this->api->verify = 'FAILURE';
        $e = null;
        try {
            $p->parseWebhook($hook(['id' => 'Y', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'resource' => []]));
        } catch (\RuntimeException $ex) {
            $e = $ex->getMessage();
        }
        self::assertSame('PayPal webhook signature not verified', $e, 'forged webhook refused');

        $noWebhookSite = $this->siteWithPaypal(['clientId' => 'cid', 'secret' => 'good']);
        $noHookProvider = $this->providerForSite($noWebhookSite);
        $noHookHook = fn(array $event) => (new ServerRequest('https://shop/_commerce/payment/webhook/paypal', 'POST'))
            ->withAttribute('site', $noWebhookSite)
            ->withHeader('PAYPAL-TRANSMISSION-ID', 't1')
            ->withBody((new StreamFactory())->createStream(json_encode($event)));
        $e = null;
        try {
            $noHookProvider->parseWebhook($noHookHook(['id' => 'Z']));
        } catch (\RuntimeException $ex) {
            $e = $ex->getMessage();
        }
        self::assertTrue(str_contains((string)$e, 'webhookId'), 'webhook without webhookId refused');
    }

    #[Test]
    public function refundWebhooks(): void
    {
        $site = $this->siteWithPaypal(['clientId' => 'cid', 'secret' => 'good', 'sandbox' => true, 'webhookId' => 'WH1', 'brandName' => 'Demo']);
        $p = $this->providerForSite($site);
        $this->api->orders['PP0'] = ['status' => 'COMPLETED', 'amount' => ['value' => '49.90', 'currency_code' => 'CHF'], 'capture' => ['value' => '49.90', 'currency_code' => 'CHF']];
        // the simulator only verifies an event that comes back exactly as it was sent (as PayPal does)
        $hook = function (array|string $event) use ($site): ServerRequest {
            $this->api->signedBody = is_string($event) ? $event : json_encode($event);
            return (new ServerRequest('https://shop/_commerce/payment/webhook/paypal', 'POST'))
                ->withAttribute('site', $site)
                ->withHeader('PAYPAL-TRANSMISSION-ID', 't1')
                ->withBody((new StreamFactory())->createStream($this->api->signedBody));
        };
        $up = [['rel' => 'self', 'href' => 'https://api.sandbox.paypal.com/v2/payments/refunds/RF9'], ['rel' => 'up', 'href' => 'https://api.sandbox.paypal.com/v2/payments/captures/CAP-PP0']];

        $n = $p->parseWebhook($hook(['id' => 'WH-R1', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => [
            'id' => 'RF9', 'status' => 'COMPLETED', 'amount' => ['value' => '10.5', 'currency_code' => 'CHF'],
            'custom_id' => 'wsc-refund-1-GS-1-10.50', 'create_time' => '2026-12-20T10:00:00Z', 'links' => $up,
        ]]));
        self::assertSame(
            ['PP0', 'refunded', 'RF9', '10.50', 'CHF', false, true, strtotime('2026-12-20T10:00:00Z')],
            [$n?->reference, $n?->status, $n?->refund?->reference, $n?->refund?->amount, $n?->refund?->currency, $n?->refund?->reversal, $n?->refund?->startedByShop(), $n?->refund?->createdAt],
            'refund completed: the sale is found through the capture, request id of the shop recognized'
        );

        $n = $p->parseWebhook($hook(['id' => 'WH-R2', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => ['id' => 'RF10', 'status' => 'PENDING', 'amount' => ['value' => '3.00', 'currency_code' => 'CHF'], 'links' => $up]]));
        self::assertSame(['pending', false], [$n?->refund?->status, $n?->refund?->startedByShop()], 'pending refund made in the PayPal account');

        $n = $p->parseWebhook($hook(['id' => 'WH-R3', 'event_type' => 'PAYMENT.CAPTURE.REVERSED', 'resource' => ['id' => 'RV1', 'status' => 'COMPLETED', 'amount' => ['value' => '49.90', 'currency_code' => 'CHF'], 'links' => $up]]));
        self::assertSame(['PP0', 'refunded', true], [$n?->reference, $n?->refund?->status, $n?->refund?->reversal], 'reversal (chargeback)');

        $n = $p->parseWebhook($hook(['id' => 'WH-R4', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => ['id' => 'RF11', 'status' => 'FAILED', 'amount' => ['value' => '1.00', 'currency_code' => 'CHF'], 'links' => $up]]));
        self::assertSame('failed', $n?->refund?->status, 'failed refund');

        self::assertNull($p->parseWebhook($hook(['id' => 'WH-R5', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => ['id' => 'RF12', 'amount' => ['value' => '1.00', 'currency_code' => 'CHF']]])), 'no capture link → ignored (logged)');
    }

    #[Test]
    public function refundHandling(): void
    {
        $site = $this->siteWithPaypal(['clientId' => 'cid', 'secret' => 'good', 'sandbox' => true, 'webhookId' => 'WH1', 'brandName' => 'Demo']);
        $p = $this->providerForSite($site);

        // Seed captured order PP0 (49.90 CHF) and voided PP2 for later checks.
        $this->api->orders['PP0'] = [
            'status' => 'COMPLETED',
            'amount' => ['value' => '49.90', 'currency_code' => 'CHF'],
            'capture' => ['value' => '49.90', 'currency_code' => 'CHF'],
        ];
        $this->api->orders['PP2'] = [
            'status' => 'VOIDED',
            'amount' => ['value' => '5.00', 'currency_code' => 'CHF'],
        ];

        $ord = ['site' => 'main', 'order_number' => 'DEMO-1'];
        $sale = ['status' => 'paid', 'reference' => 'PP0'];

        self::assertSame(
            [true, false, false],
            [
                $p->canRefund($ord, $sale),
                $p->canRefund($ord, ['status' => 'pending', 'reference' => 'PP0']),
                $p->canRefund($ord, ['status' => 'paid', 'reference' => '']),
            ],
            'canRefund: paid + configured'
        );

        $rr = $p->refund($ord, $sale, '10.5', 'CHF', 'wsc-refund-1-GS-1-10.50', 'Credit memo GS-1');
        self::assertSame(['refunded', 'RF0'], [$rr->status, $rr->reference], 'partial refund → refunded, refund id');

        $rb = $this->api->refunds['wsc-refund-1-GS-1-10.50']['body'];
        self::assertSame([['value' => '10.50', 'currency_code' => 'CHF'], 'Credit memo GS-1', 'wsc-refund-1-GS-1-10.50'], [$rb['amount'], $rb['note_to_payer'], $rb['custom_id']], 'refund body: amount, note, request id as custom_id (comes back in the webhook), on the capture of the order');

        $rr2 = $p->refund($ord, $sale, '10.5', 'CHF', 'wsc-refund-1-GS-1-10.50', 'Credit memo GS-1');
        self::assertSame(['RF0', 1], [$rr2->reference, count($this->api->refunds)], 'same request id → same refund, no second payout');

        $rr = $p->refund($ord, $sale, '40.00', 'CHF', 'wsc-refund-1-GS-2-40.00', 'x');
        self::assertSame(['failed', true], [$rr->status, str_contains($rr->message, 'REFUND_AMOUNT_EXCEEDED')], 'more than left → failed with PayPal issue');

        $this->api->refundStatus = 'PENDING';
        $rr = $p->refund($ord, $sale, '5.00', 'CHF', 'wsc-refund-1-GS-3-5.00', 'x');
        self::assertSame(['pending', 'RF1'], [$rr->status, $rr->reference], 'pending refund');

        $this->api->refundStatus = 'COMPLETED';
        $rr = $p->refund($ord, ['status' => 'paid', 'reference' => 'PP2'], '1.00', 'CHF', 'r', 'x');
        self::assertSame(['failed', true], [$rr->status, str_contains($rr->message, 'no refundable capture')], 'voided order: no capture → failed');
    }

    #[Test]
    public function configurationCurrencyAndLiveHost(): void
    {
        $unconfSite = $this->siteWithPaypal([]);
        $unconf = $this->providerForSite($unconfSite);
        self::assertSame('failed', $unconf->start($this->paymentRequest('1.00'))->paymentStatus, 'not configured → start failed');

        $badSite = $this->siteWithPaypal(['clientId' => 'cid', 'secret' => 'wrong']);
        $bad = $this->providerForSite($badSite);
        $e = null;
        try {
            $bad->start($this->paymentRequest('1.00'));
        } catch (\RuntimeException $ex) {
            $e = $ex->getMessage();
        }
        self::assertTrue(str_contains((string)$e, 'authentication failed'), 'wrong secret → clear error');

        $site = $this->siteWithPaypal(['clientId' => 'cid', 'secret' => 'good', 'sandbox' => true, 'webhookId' => 'WH1']);
        $p = $this->providerForSite($site);
        self::assertSame([true, true, false], [$p->isAvailable('CHF'), $p->isAvailable('EUR'), $p->isAvailable('XYZ')], 'currency check');

        $liveSite = $this->siteWithPaypal(['clientId' => 'cid', 'secret' => 'good', 'sandbox' => false]);
        $live = $this->providerForSite($liveSite);
        $live->start($this->paymentRequest('1.00'));
        $lastCall = end($this->api->calls);
        self::assertFalse($lastCall[3], 'live host when sandbox off');
    }
}

final class PayPalSimulator
{
    public array $calls = [];
    public array $orders = [];
    public string $verify = 'SUCCESS';
    /** Raw body of the webhook under test: verification fails unless webhook_event is exactly this. */
    public ?string $signedBody = null;
    public bool $alreadyCaptured = false;
    public array $refunds = [];
    public string $refundStatus = 'COMPLETED';

    public function handle(\Psr\Http\Message\RequestInterface $r): \Psr\Http\Message\ResponseInterface
    {
        $path = $r->getUri()->getPath();
        $method = $r->getMethod();
        $this->calls[] = [$method, $path, $r->getHeaderLine('PayPal-Request-Id'), str_contains($r->getUri()->getHost(), 'sandbox')];
        $json = fn(int $s, array $d) => new \TYPO3\CMS\Core\Http\Response(
            (new \TYPO3\CMS\Core\Http\StreamFactory())->createStream(json_encode($d)),
            $s
        );
        if ($path === '/v1/oauth2/token') {
            return $r->getHeaderLine('Authorization') === 'Basic ' . base64_encode('cid:good')
                ? $json(200, ['access_token' => 'tok', 'expires_in' => 3600])
                : $json(401, ['error' => 'invalid_client']);
        }
        if ($path === '/v2/checkout/orders' && $method === 'POST') {
            $b = json_decode((string)$r->getBody(), true);
            $id = 'PP' . count($this->orders);
            $this->orders[$id] = ['status' => 'PAYER_ACTION_REQUIRED', 'amount' => $b['purchase_units'][0]['amount'], 'body' => $b];
            return $json(201, ['id' => $id, 'status' => 'PAYER_ACTION_REQUIRED', 'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=' . $id]]]);
        }
        if (preg_match('#^/v2/checkout/orders/([^/]+)(/capture)?$#', $path, $m)) {
            $o = &$this->orders[$m[1]];
            if (($m[2] ?? '') === '/capture') {
                if ($this->alreadyCaptured) {
                    $o['status'] = 'COMPLETED';
                    $o['capture'] = $o['amount'];
                    return $json(422, ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'ORDER_ALREADY_CAPTURED']]]);
                }
                $o['status'] = 'COMPLETED';
                $o['capture'] = $o['captureOverride'] ?? $o['amount'];
            }
            $out = ['id' => $m[1], 'status' => $o['status']];
            if ($o['status'] === 'COMPLETED') {
                $out['purchase_units'] = [['payments' => ['captures' => [['id' => 'CAP-' . $m[1], 'status' => $o['captureStatus'] ?? 'COMPLETED', 'amount' => ['value' => $o['capture']['value'], 'currency_code' => $o['capture']['currency_code']]]]]]];
            }
            return $json(200, $out);
        }
        if (preg_match('#^/v2/payments/captures/CAP-([^/]+)/refund$#', $path, $m)) {
            $b = json_decode((string)$r->getBody(), true);
            $o = $this->orders[$m[1]] ?? null;
            $done = array_sum(array_column(array_filter($this->refunds, fn($x) => $x['order'] === $m[1]), 'value'));
            if ($o === null || $b['amount']['value'] + $done > $o['capture']['value'] + 0.001) {
                return $json(422, ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'REFUND_AMOUNT_EXCEEDED']]]);
            }
            $rid = $r->getHeaderLine('PayPal-Request-Id');
            if (!isset($this->refunds[$rid])) {
                $this->refunds[$rid] = ['order' => $m[1], 'value' => (float)$b['amount']['value'], 'body' => $b, 'id' => 'RF' . count($this->refunds)];
            }
            return $json(201, ['id' => $this->refunds[$rid]['id'], 'status' => $this->refundStatus, 'status_details' => $this->refundStatus === 'PENDING' ? ['reason' => 'ECHECK'] : null]);
        }
        if (preg_match('#^/v2/payments/captures/CAP-([^/]+)$#', $path, $m) && $method === 'GET') {
            return isset($this->orders[$m[1]])
                ? $json(200, ['id' => 'CAP-' . $m[1], 'status' => 'REFUNDED', 'supplementary_data' => ['related_ids' => ['order_id' => $m[1]]]])
                : $json(404, ['name' => 'RESOURCE_NOT_FOUND']);
        }
        if ($path === '/v1/notifications/verify-webhook-signature') {
            $exact = $this->signedBody === null || str_ends_with((string)$r->getBody(), '"webhook_event":' . $this->signedBody . '}');
            return $json(200, ['verification_status' => $exact ? $this->verify : 'FAILURE']);
        }
        return $json(404, ['name' => 'NOT_FOUND']);
    }
}
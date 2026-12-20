<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment\Provider;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Payment\DelayedPaymentProviderInterface;
use WapplerSystems\Commerce\Payment\OnlinePaymentProviderInterface;
use WapplerSystems\Commerce\Payment\PaymentRequest;
use WapplerSystems\Commerce\Payment\PaymentResult;
use WapplerSystems\Commerce\Payment\RefundingProviderInterface;
use WapplerSystems\Commerce\Payment\RefundNotice;
use WapplerSystems\Commerce\Payment\RefundResult;
use WapplerSystems\Commerce\Payment\WebhookNotification;

/**
 * PayPal Checkout (Orders API v2, intent CAPTURE) with PayPal's hosted approval page.
 *
 * - start(): creates a PayPal order (amount, order number as invoice id, return/cancel URL) and redirects to the
 *   "payer-action" link. The PayPal order id is the transaction reference.
 * - verify() on return: captures an approved order (idempotent request id) and checks the captured amount and
 *   currency against the transaction – only then "paid".
 * - parseWebhook(): signature checked by PayPal (verify-webhook-signature with commerce.paypal.webhookId);
 *   PAYMENT.CAPTURE.COMPLETED / DENIED / PENDING, and CHECKOUT.ORDER.APPROVED is captured (customer closed the
 *   browser before coming back). PAYMENT.CAPTURE.REFUNDED / REVERSED become a RefundNotice (result of a pending
 *   refund of the shop, a refund made in the PayPal account, a chargeback) – see RefundNoticeHandler.
 * - refund(): refunds (part of) the capture of the PayPal order – the credit memo total, idempotent per request id.
 *
 * - A payment method may stand for one local payment method PayPal processes (provider_methods: bancontact, blik, eps,
 *   ideal, mybank, p24): the order then carries that payment source instead of "paypal", the customer is sent to the
 *   bank's page and PayPal completes the order on approval (ORDER_COMPLETE_ON_PAYMENT_APPROVAL) – no capture call, the
 *   return check and webhooks see a COMPLETED order. Which of them work depends on the PayPal account.
 *
 * Configuration per site: commerce.paypal.clientId, .secret (better "%env(PAYPAL_SECRET)%"), .sandbox, .webhookId,
 * .brandName. Webhook URL to register at PayPal: <site base>_commerce/payment/webhook/paypal
 */
final class PaypalProvider implements OnlinePaymentProviderInterface, RefundingProviderInterface, DelayedPaymentProviderInterface
{
    public const IDENTIFIER = 'paypal';
    private const ZERO_DECIMAL = ['HUF', 'JPY', 'TWD'];
    /** Local payment methods via PayPal with a redirect to the bank (Orders API payment sources); blik and p24 need the e-mail */
    public const ALTERNATIVE_METHODS = ['bancontact', 'blik', 'eps', 'ideal', 'mybank', 'p24'];
    private const CURRENCIES = ['AUD', 'BRL', 'CAD', 'CNY', 'CZK', 'DKK', 'EUR', 'HKD', 'HUF', 'ILS', 'JPY', 'MYR', 'MXN', 'TWD', 'NZD', 'NOK', 'PHP', 'PLN', 'GBP', 'SGD', 'SEK', 'CHF', 'THB', 'USD'];

    /** @var array<string, array{token: string, expires: int}> */
    private array $tokens = [];

    public function __construct(
        private readonly RequestFactory $http,
        private readonly SiteFinder $siteFinder,
        private readonly LoggerInterface $logger,
    ) {}

    public function getIdentifier(): string
    {
        return self::IDENTIFIER;
    }

    public function getLabel(): string
    {
        return 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:paymentmethod.provider.paypal';
    }

    public function isAvailable(string $currency): bool
    {
        if (!in_array(strtoupper($currency), self::CURRENCIES, true)) {
            return false;
        }
        $site = ($GLOBALS['TYPO3_REQUEST'] ?? null)?->getAttribute('site');
        return !$site instanceof Site || $this->config($site) !== null;
    }

    public function initiate(array $order): PaymentResult
    {
        return PaymentResult::failed('online provider');
    }

    public function start(PaymentRequest $request): PaymentResult
    {
        $config = $this->config($this->siteFinder->getSiteByIdentifier((string)$request->order['site']));
        if ($config === null) {
            return PaymentResult::failed('PayPal is not configured (commerce.paypal.clientId / secret)');
        }
        $body = [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $request->orderNumber,
                'invoice_id' => $request->orderNumber . '-' . $request->transactionUid,
                'custom_id' => (string)$request->transactionUid,
                'amount' => ['currency_code' => strtoupper($request->currency), 'value' => self::amount($request->amount, $request->currency)],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => array_filter([
                'return_url' => $request->returnUrl,
                'cancel_url' => $request->cancelUrl,
                'user_action' => 'PAY_NOW',
                'shipping_preference' => 'NO_SHIPPING',
                'locale' => self::locale($request->language),
                'brand_name' => $config['brandName'] !== '' ? mb_substr($config['brandName'], 0, 127) : null,
            ])]],
        ];
        $alternative = array_values(array_intersect($request->providerMethods, self::ALTERNATIVE_METHODS))[0] ?? null;
        if ($alternative !== null) {
            $context = $body['payment_source']['paypal']['experience_context'];
            unset($context['user_action'], $context['shipping_preference']);
            $order = $request->order;
            $name = trim((string)($order['billing_first_name'] ?? '') . ' ' . (string)($order['billing_last_name'] ?? ''));
            $body['payment_source'] = [$alternative => array_filter([
                // the account holder as the bank shows it; the company when the order has no person's name
                'name' => mb_substr($name !== '' ? $name : (string)($order['billing_company'] ?? ''), 0, 300),
                'country_code' => strtoupper((string)($order['billing_country'] ?? '')),
                'email' => in_array($alternative, ['blik', 'p24'], true) && $request->email !== '' ? $request->email : null,
                'experience_context' => $context,
            ], static fn($value) => $value !== null && $value !== '')];
            $body['processing_instruction'] = 'ORDER_COMPLETE_ON_PAYMENT_APPROVAL';
        }
        $response = $this->api($config, 'POST', '/v2/checkout/orders', $body, 'wsc-order-' . $request->transactionUid);
        $approve = '';
        foreach ($response['links'] ?? [] as $link) {
            if (in_array($link['rel'] ?? '', ['payer-action', 'approve'], true)) {
                $approve = (string)$link['href'];
            }
        }
        if (($response['id'] ?? '') === '' || $approve === '') {
            return PaymentResult::failed('PayPal: no approval link (' . ($response['_error'] ?? 'unexpected answer') . ')');
        }
        return PaymentResult::redirect($approve, (string)$response['id']);
    }

    public function verify(array $transaction, ServerRequestInterface $request): string
    {
        $site = $request->getAttribute('site');
        $config = $site instanceof Site ? $this->config($site) : null;
        if ($config === null) {
            return 'pending';
        }
        return $this->settle($config, (string)$transaction['reference'], (string)$transaction['amount'], (string)$transaction['currency']);
    }

    /** Approved and captured, but the capture is still pending (e-check, review) – PAYMENT.CAPTURE.COMPLETED follows. */
    public function isProcessing(array $transaction, Site $site): bool
    {
        $config = $this->config($site);
        if ($config === null || (string)$transaction['reference'] === '') {
            return false;
        }
        $order = $this->api($config, 'GET', '/v2/checkout/orders/' . rawurlencode((string)$transaction['reference']));
        return ($order['status'] ?? '') === 'COMPLETED'
            && ($order['purchase_units'][0]['payments']['captures'][0]['status'] ?? '') === 'PENDING';
    }

    public function parseWebhook(ServerRequestInterface $request): ?WebhookNotification
    {
        $site = $request->getAttribute('site');
        $config = $site instanceof Site ? $this->config($site) : null;
        if ($config === null || $config['webhookId'] === '') {
            throw new \RuntimeException('PayPal webhook without commerce.paypal.webhookId – cannot verify the signature');
        }
        $body = (string)$request->getBody();
        $event = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        // PayPal checks the signature against the event exactly as it was sent, so the body goes back verbatim: a
        // decoded and re-encoded event is not the same – "breakdown":{} would come back as [] (CHECKOUT.ORDER.APPROVED
        // has it) and the signature fails.
        $check = $this->api($config, 'POST', '/v1/notifications/verify-webhook-signature', substr(json_encode([
            'auth_algo' => $request->getHeaderLine('PAYPAL-AUTH-ALGO'),
            'cert_url' => $request->getHeaderLine('PAYPAL-CERT-URL'),
            'transmission_id' => $request->getHeaderLine('PAYPAL-TRANSMISSION-ID'),
            'transmission_sig' => $request->getHeaderLine('PAYPAL-TRANSMISSION-SIG'),
            'transmission_time' => $request->getHeaderLine('PAYPAL-TRANSMISSION-TIME'),
            'webhook_id' => $config['webhookId'],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 0, -1) . ',"webhook_event":' . trim($body) . '}');
        if (($check['verification_status'] ?? '') !== 'SUCCESS') {
            throw new \RuntimeException('PayPal webhook signature not verified');
        }
        $type = (string)($event['event_type'] ?? '');
        $resource = (array)($event['resource'] ?? []);
        if ($type === 'PAYMENT.CAPTURE.REFUNDED' || $type === 'PAYMENT.CAPTURE.REVERSED') {
            return $this->refundNotification($config, $event, $type, $resource, $body);
        }
        $orderId = (string)($resource['supplementary_data']['related_ids']['order_id'] ?? '');
        [$reference, $status] = match ($type) {
            'PAYMENT.CAPTURE.COMPLETED' => [$orderId, 'paid'],
            'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.DECLINED' => [$orderId, 'failed'],
            'PAYMENT.CAPTURE.PENDING' => [$orderId, 'pending'],
            // approved but the customer never came back: capture here (the amount check needs the transaction, so
            // the capture result is only "paid" when PayPal reports a completed capture)
            'CHECKOUT.ORDER.APPROVED' => [(string)($resource['id'] ?? ''), $this->settle($config, (string)($resource['id'] ?? ''), '', '')],
            default => ['', ''],
        };
        if ($reference === '' || $status === '') {
            return null;
        }
        return new WebhookNotification((string)($event['id'] ?? ''), $type, $reference, $status, $body);
    }

    /**
     * Refund or reversal of a capture. The resource is the refund; it names its capture only by link, and the capture
     * names the PayPal order – the reference of the sale. The refund's custom_id is the shop's request id when the
     * shop started it (refund()).
     */
    private function refundNotification(array $config, array $event, string $type, array $resource, string $body): ?WebhookNotification
    {
        $capture = '';
        foreach ((array)($resource['links'] ?? []) as $link) {
            if (($link['rel'] ?? '') === 'up' && preg_match('#/v2/payments/captures/([^/?]+)#', (string)($link['href'] ?? ''), $m)) {
                $capture = $m[1];
            }
        }
        $orderId = $capture !== ''
            ? (string)($this->api($config, 'GET', '/v2/payments/captures/' . rawurlencode($capture))['supplementary_data']['related_ids']['order_id'] ?? '')
            : '';
        if ($orderId === '') {
            $this->logger->warning('PayPal webhook {type} {event}: no PayPal order found for the refund {refund}', ['type' => $type, 'event' => $event['id'] ?? '', 'refund' => $resource['id'] ?? '']);
            return null;
        }
        $status = match (strtoupper((string)($resource['status'] ?? 'COMPLETED'))) {
            'COMPLETED' => 'refunded',
            'PENDING' => 'pending',
            default => 'failed', // FAILED, CANCELLED
        };
        $created = strtotime((string)($resource['create_time'] ?? ''));
        $notice = new RefundNotice(
            (string)($resource['id'] ?? ''),
            $status,
            bcadd((string)($resource['amount']['value'] ?? '0'), '0', 2),
            strtoupper((string)($resource['amount']['currency_code'] ?? '')),
            $type === 'PAYMENT.CAPTURE.REVERSED',
            (string)($resource['custom_id'] ?? ''),
            $created === false ? 0 : $created,
        );
        return new WebhookNotification((string)($event['id'] ?? ''), $type, $orderId, $status, $body, $notice);
    }

    public function canRefund(array $order, array $transaction): bool
    {
        return $transaction['status'] === 'paid'
            && (string)$transaction['reference'] !== ''
            && $this->config($this->siteFinder->getSiteByIdentifier((string)$order['site'])) !== null;
    }

    public function refund(array $order, array $transaction, string $amount, string $currency, string $requestId, string $note): RefundResult
    {
        $config = $this->config($this->siteFinder->getSiteByIdentifier((string)$order['site']));
        if ($config === null) {
            return RefundResult::failed('PayPal is not configured');
        }
        $paypalOrder = $this->api($config, 'GET', '/v2/checkout/orders/' . rawurlencode((string)$transaction['reference']));
        $capture = '';
        foreach ($paypalOrder['purchase_units'][0]['payments']['captures'] ?? [] as $candidate) {
            if (in_array($candidate['status'] ?? '', ['COMPLETED', 'PARTIALLY_REFUNDED'], true)) {
                $capture = (string)$candidate['id'];
            }
        }
        if ($capture === '') {
            return RefundResult::failed('PayPal: no refundable capture for order ' . $transaction['reference'] . (isset($paypalOrder['_error']) ? ' (' . $paypalOrder['_error'] . ')' : ''));
        }
        $response = $this->api($config, 'POST', '/v2/payments/captures/' . rawurlencode($capture) . '/refund', [
            'amount' => ['value' => self::amount($amount, $currency), 'currency_code' => strtoupper($currency)],
            'note_to_payer' => mb_substr($note, 0, 255),
            // comes back in the refund webhook: tells a refund of the shop from one made in the PayPal account
            'custom_id' => mb_substr($requestId, 0, 127),
        ], mb_substr($requestId, 0, 108));
        if (isset($response['_error'])) {
            return RefundResult::failed('PayPal: ' . $response['_error']);
        }
        $id = (string)($response['id'] ?? '');
        return match ((string)($response['status'] ?? '')) {
            'COMPLETED' => RefundResult::refunded($id),
            'PENDING' => RefundResult::pending($id, (string)($response['status_details']['reason'] ?? '')),
            default => RefundResult::failed('PayPal: refund ' . ($response['status'] ?? 'without status')),
        };
    }

    /**
     * Status of a PayPal order, capturing it when it is approved. $amount/$currency '' = no amount check (webhook,
     * the capture belongs to the order we created).
     *
     * @return 'paid'|'pending'|'failed'
     */
    private function settle(array $config, string $orderId, string $amount, string $currency): string
    {
        if ($orderId === '') {
            return 'pending';
        }
        $order = $this->api($config, 'GET', '/v2/checkout/orders/' . rawurlencode($orderId));
        if (($order['status'] ?? '') === 'APPROVED') {
            $order = $this->api($config, 'POST', '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture', new \stdClass(), 'wsc-capture-' . $orderId);
            if (isset($order['_error'])) {
                // e.g. ORDER_ALREADY_CAPTURED from a parallel webhook: read the current state
                $order = $this->api($config, 'GET', '/v2/checkout/orders/' . rawurlencode($orderId));
            }
        }
        $status = (string)($order['status'] ?? '');
        if ($status === 'VOIDED') {
            return 'failed';
        }
        if ($status !== 'COMPLETED') {
            return 'pending';
        }
        $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? [];
        $captureStatus = (string)($capture['status'] ?? '');
        if (in_array($captureStatus, ['DECLINED', 'FAILED'], true)) {
            return 'failed';
        }
        if ($captureStatus !== 'COMPLETED') {
            return 'pending';
        }
        if ($amount !== '') {
            $paid = (string)($capture['amount']['value'] ?? '');
            $paidCurrency = strtoupper((string)($capture['amount']['currency_code'] ?? ''));
            if ($paidCurrency !== strtoupper($currency) || bccomp($paid, self::amount($amount, $currency), 2) !== 0) {
                $this->logger->error('PayPal order {id}: captured {paid} {pc}, expected {amount} {currency}', ['id' => $orderId, 'paid' => $paid, 'pc' => $paidCurrency, 'amount' => $amount, 'currency' => $currency]);
                return 'failed';
            }
        }
        return 'paid';
    }

    /** @return array{clientId: string, secret: string, sandbox: bool, webhookId: string, brandName: string}|null */
    private function config(Site $site): ?array
    {
        $settings = $site->getSettings();
        $clientId = trim((string)$settings->get('commerce.paypal.clientId', ''));
        $secret = trim((string)$settings->get('commerce.paypal.secret', ''));
        if ($clientId === '' || $secret === '') {
            return null;
        }
        return [
            'clientId' => $clientId,
            'secret' => $secret,
            'sandbox' => (bool)$settings->get('commerce.paypal.sandbox', true),
            'webhookId' => trim((string)$settings->get('commerce.paypal.webhookId', '')),
            'brandName' => trim((string)$settings->get('commerce.paypal.brandName', '')),
        ];
    }

    /**
     * Call the REST API (body: data to encode, or ready JSON). Errors are returned as "_error" (status and PayPal's issue), not thrown – except
     * authentication, which means misconfiguration.
     *
     * @return array<string, mixed>
     */
    private function api(array $config, string $method, string $path, array|\stdClass|string|null $body = null, string $requestId = ''): array
    {
        $headers = ['Authorization' => 'Bearer ' . $this->token($config), 'Content-Type' => 'application/json', 'Prefer' => 'return=representation'];
        if ($requestId !== '') {
            $headers['PayPal-Request-Id'] = $requestId;
        }
        $options = ['headers' => $headers, 'http_errors' => false, 'timeout' => 20];
        if ($body !== null) {
            // a string is JSON already and sent as it is
            $options['body'] = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_SLASHES);
        }
        $response = $this->http->request(self::base($config) . $path, $method, $options);
        $data = json_decode((string)$response->getBody(), true) ?: [];
        if ($response->getStatusCode() >= 400) {
            $issue = (string)($data['details'][0]['issue'] ?? $data['name'] ?? '');
            $this->logger->warning('PayPal {method} {path}: HTTP {status} {issue}', ['method' => $method, 'path' => $path, 'status' => $response->getStatusCode(), 'issue' => $issue, 'debugId' => $data['debug_id'] ?? '']);
            $data['_error'] = $response->getStatusCode() . ' ' . $issue;
        }
        return $data;
    }

    private function token(array $config): string
    {
        $key = $config['clientId'] . '|' . (int)$config['sandbox'];
        if (($this->tokens[$key]['expires'] ?? 0) > time() + 60) {
            return $this->tokens[$key]['token'];
        }
        $response = $this->http->request(self::base($config) . '/v1/oauth2/token', 'POST', [
            'auth' => [$config['clientId'], $config['secret']],
            'form_params' => ['grant_type' => 'client_credentials'],
            'http_errors' => false,
            'timeout' => 20,
        ]);
        $data = json_decode((string)$response->getBody(), true) ?: [];
        if ($response->getStatusCode() !== 200 || ($data['access_token'] ?? '') === '') {
            throw new \RuntimeException('PayPal authentication failed (HTTP ' . $response->getStatusCode() . ') – check commerce.paypal.clientId / secret / sandbox');
        }
        $this->tokens[$key] = ['token' => (string)$data['access_token'], 'expires' => time() + (int)($data['expires_in'] ?? 300)];
        return $this->tokens[$key]['token'];
    }

    private static function base(array $config): string
    {
        return $config['sandbox'] ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
    }

    private static function amount(string $amount, string $currency): string
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true) ? bcadd($amount, '0', 0) : bcadd($amount, '0', 2);
    }

    private static function locale(string $language): ?string
    {
        return match (strtolower(substr($language, 0, 2))) {
            'de' => 'de-DE', 'fr' => 'fr-FR', 'it' => 'it-IT', 'nl' => 'nl-NL', 'es' => 'es-ES', 'en' => 'en-US',
            default => null,
        };
    }
}

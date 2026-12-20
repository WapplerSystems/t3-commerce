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
 * Stripe Checkout (hosted payment page, mode "payment"). Which payment methods the customer sees (cards, SEPA
 * debit, Klarna, Apple Pay, …) is set in the Stripe dashboard, not here.
 *
 * - start(): creates a Checkout Session for the order total and redirects to its URL. The session id (cs_…) is the
 *   transaction reference.
 * - verify() on return: reads the session – "paid" only when Stripe says so and amount and currency match. A session
 *   that is complete but unpaid is a delayed method (SEPA debit): "pending" until the webhook reports the outcome.
 * - parseWebhook(): signature checked locally (HMAC-SHA256 with the endpoint's signing secret, over the body exactly
 *   as sent). checkout.session.completed / async_payment_succeeded / async_payment_failed / expired set the status of
 *   the sale; refund.created / refund.updated / refund.failed / charge.refund.updated and charge.dispute.created
 *   become a RefundNotice (see RefundNoticeHandler).
 * - refund(): refunds (part of) the payment intent of the session, idempotent per request id; the request id goes
 *   into the refund's metadata so its webhook can tell a refund of the shop from one made in the dashboard.
 *
 * Configuration per site: commerce.stripe.secretKey (better "%env(STRIPE_SECRET_KEY)%"; sk_test_… = test mode),
 * .webhookSecret (whsec_…). Webhook URL to register at Stripe: <site base>_commerce/payment/webhook/stripe
 */
final class StripeProvider implements OnlinePaymentProviderInterface, RefundingProviderInterface, DelayedPaymentProviderInterface
{
    public const IDENTIFIER = 'stripe';
    private const API = 'https://api.stripe.com';
    /** how old a signed webhook may be (Stripe's own libraries use 5 minutes) */
    private const TOLERANCE = 300;
    /** amounts in these currencies have no minor unit (https://docs.stripe.com/currencies#zero-decimal) */
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    private const REFUND_EVENTS = ['refund.created', 'refund.updated', 'refund.failed', 'charge.refund.updated'];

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
        return 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:paymentmethod.provider.stripe';
    }

    public function isAvailable(string $currency): bool
    {
        if (preg_match('/^[A-Za-z]{3}$/', $currency) !== 1) {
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
            return PaymentResult::failed('Stripe is not configured (commerce.stripe.secretKey)');
        }
        $metadata = ['order_number' => $request->orderNumber, 'transaction' => (string)$request->transactionUid];
        $session = $this->api($config, 'POST', '/v1/checkout/sessions', array_filter([
            'mode' => 'payment',
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($request->currency),
                    'unit_amount' => self::minor($request->amount, $request->currency),
                    // one line for the order: the shop has already done the pricing (discounts, shipping, fees)
                    'product_data' => ['name' => $request->orderNumber],
                ],
            ]],
            'success_url' => $request->returnUrl,
            'cancel_url' => $request->cancelUrl,
            'customer_email' => $request->email !== '' ? $request->email : null,
            'client_reference_id' => (string)$request->transactionUid,
            'locale' => self::locale($request->language),
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
            // the shop's payment method may stand for one Stripe method (a "Wero" method → only Wero on the hosted page);
            // without it Stripe shows every method enabled in the Dashboard that fits currency and amount
            'allowed_payment_method_types' => $request->providerMethods !== [] ? $request->providerMethods : null,
        ], static fn($value) => $value !== null), 'wsc-order-' . $request->transactionUid);
        if (($session['id'] ?? '') === '' || ($session['url'] ?? '') === '') {
            return PaymentResult::failed('Stripe: no checkout session (' . ($session['_error'] ?? 'unexpected answer') . ')');
        }
        return PaymentResult::redirect((string)$session['url'], (string)$session['id']);
    }

    public function verify(array $transaction, ServerRequestInterface $request): string
    {
        $site = $request->getAttribute('site');
        $config = $site instanceof Site ? $this->config($site) : null;
        if ($config === null || (string)$transaction['reference'] === '') {
            return 'pending';
        }
        $session = $this->api($config, 'GET', '/v1/checkout/sessions/' . rawurlencode((string)$transaction['reference']));
        return $this->sessionStatus($session, (string)$transaction['amount'], (string)$transaction['currency']);
    }

    /** Session completed but not paid yet: a delayed method (SEPA debit …) – the outcome comes with async_payment_*. */
    public function isProcessing(array $transaction, Site $site): bool
    {
        $config = $this->config($site);
        if ($config === null || (string)$transaction['reference'] === '') {
            return false;
        }
        $session = $this->api($config, 'GET', '/v1/checkout/sessions/' . rawurlencode((string)$transaction['reference']));
        return ($session['status'] ?? '') === 'complete' && ($session['payment_status'] ?? '') === 'unpaid';
    }

    public function parseWebhook(ServerRequestInterface $request): ?WebhookNotification
    {
        $site = $request->getAttribute('site');
        $config = $site instanceof Site ? $this->config($site) : null;
        if ($config === null || $config['webhookSecret'] === '') {
            throw new \RuntimeException('Stripe webhook without commerce.stripe.webhookSecret – cannot verify the signature');
        }
        $body = (string)$request->getBody();
        if (!self::signatureValid($body, $request->getHeaderLine('Stripe-Signature'), $config['webhookSecret'], time())) {
            throw new \RuntimeException('Stripe webhook signature not verified');
        }
        $event = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        $type = (string)($event['type'] ?? '');
        $object = (array)($event['data']['object'] ?? []);
        $eventId = (string)($event['id'] ?? '');
        if (in_array($type, self::REFUND_EVENTS, true) || $type === 'charge.dispute.created') {
            return $this->refundNotification($config, $eventId, $type, $object, $body);
        }
        $status = match ($type) {
            // completed but unpaid = delayed method (SEPA debit): the outcome comes with async_payment_*
            'checkout.session.completed' => ($object['payment_status'] ?? '') === 'paid' ? 'paid' : 'pending',
            'checkout.session.async_payment_succeeded' => 'paid',
            'checkout.session.async_payment_failed', 'checkout.session.expired' => 'failed',
            default => '',
        };
        $reference = (string)($object['id'] ?? '');
        if ($status === '' || !str_starts_with($reference, 'cs_')) {
            return null;
        }
        return new WebhookNotification($eventId, $type, $reference, $status, $body);
    }

    public function canRefund(array $order, array $transaction): bool
    {
        return $transaction['status'] === 'paid'
            && str_starts_with((string)$transaction['reference'], 'cs_')
            && $this->config($this->siteFinder->getSiteByIdentifier((string)$order['site'])) !== null;
    }

    public function refund(array $order, array $transaction, string $amount, string $currency, string $requestId, string $note): RefundResult
    {
        $config = $this->config($this->siteFinder->getSiteByIdentifier((string)$order['site']));
        if ($config === null) {
            return RefundResult::failed('Stripe is not configured');
        }
        $session = $this->api($config, 'GET', '/v1/checkout/sessions/' . rawurlencode((string)$transaction['reference']));
        $intent = self::id($session['payment_intent'] ?? '');
        if ($intent === '') {
            return RefundResult::failed('Stripe: no payment for session ' . $transaction['reference'] . (isset($session['_error']) ? ' (' . $session['_error'] . ')' : ''));
        }
        $refund = $this->api($config, 'POST', '/v1/refunds', [
            'payment_intent' => $intent,
            'amount' => self::minor($amount, $currency),
            'reason' => 'requested_by_customer',
            // comes back in the refund webhook: tells a refund of the shop from one made in the Stripe dashboard
            'metadata' => array_filter(['request_id' => $requestId, 'note' => mb_substr($note, 0, 500)]),
        ], $requestId);
        if (isset($refund['_error'])) {
            return RefundResult::failed('Stripe: ' . $refund['_error']);
        }
        $id = (string)($refund['id'] ?? '');
        return match ((string)($refund['status'] ?? '')) {
            'succeeded' => RefundResult::refunded($id),
            'pending', 'requires_action' => RefundResult::pending($id, (string)$refund['status']),
            default => RefundResult::failed('Stripe: refund ' . ($refund['status'] ?? 'without status') . ($refund['failure_reason'] ?? '' ? ' (' . $refund['failure_reason'] . ')' : '')),
        };
    }

    /**
     * Stripe-Signature: "t=<unix time>,v1=<hex>[,v1=…]" – HMAC-SHA256 of "<t>.<body>" with the signing secret. Several
     * v1 values while a secret is being rolled; any of them may match.
     */
    public static function signatureValid(string $body, string $header, string $secret, int $now): bool
    {
        $time = 0;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $time = (int)$value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }
        if ($time === 0 || $signatures === [] || abs($now - $time) > self::TOLERANCE) {
            return false;
        }
        $expected = hash_hmac('sha256', $time . '.' . $body, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Refund (shop or dashboard) or dispute. Both name the payment intent; the sale's reference is the checkout
     * session, which Stripe finds by payment intent.
     */
    private function refundNotification(array $config, string $eventId, string $type, array $object, string $body): ?WebhookNotification
    {
        $dispute = $type === 'charge.dispute.created';
        $intent = self::id($object['payment_intent'] ?? '');
        $sessions = $intent !== '' ? $this->api($config, 'GET', '/v1/checkout/sessions?' . http_build_query(['payment_intent' => $intent, 'limit' => 1])) : [];
        $session = (string)($sessions['data'][0]['id'] ?? '');
        if ($session === '') {
            $this->logger->warning('Stripe webhook {type} {event}: no checkout session found for {object}', ['type' => $type, 'event' => $eventId, 'object' => $object['id'] ?? '']);
            return null;
        }
        $status = $dispute ? 'refunded' : match ((string)($object['status'] ?? '')) {
            'succeeded' => 'refunded',
            'pending', 'requires_action' => 'pending',
            default => 'failed', // failed, canceled
        };
        $currency = strtoupper((string)($object['currency'] ?? ''));
        $notice = new RefundNotice(
            (string)($object['id'] ?? ''),
            $status,
            self::major((int)($object['amount'] ?? 0), $currency),
            $currency,
            $dispute,
            $dispute ? '' : (string)($object['metadata']['request_id'] ?? ''),
            (int)($object['created'] ?? 0),
        );
        return new WebhookNotification($eventId, $type, $session, $status, $body, $notice);
    }

    /**
     * @param array<string, mixed> $session
     * @return 'paid'|'pending'|'failed'
     */
    private function sessionStatus(array $session, string $amount, string $currency): string
    {
        if (($session['status'] ?? '') === 'expired') {
            return 'failed';
        }
        if (($session['status'] ?? '') !== 'complete' || ($session['payment_status'] ?? '') !== 'paid') {
            return 'pending';
        }
        $paid = (int)($session['amount_total'] ?? -1);
        $paidCurrency = strtoupper((string)($session['currency'] ?? ''));
        if ($paidCurrency !== strtoupper($currency) || $paid !== self::minor($amount, $currency)) {
            $this->logger->error('Stripe session {id}: paid {paid} {pc} (minor unit), expected {amount} {currency}', ['id' => $session['id'] ?? '', 'paid' => $paid, 'pc' => $paidCurrency, 'amount' => $amount, 'currency' => $currency]);
            return 'failed';
        }
        return 'paid';
    }

    /** @return array{secretKey: string, webhookSecret: string}|null */
    private function config(Site $site): ?array
    {
        $settings = $site->getSettings();
        $secretKey = trim((string)$settings->get('commerce.stripe.secretKey', ''));
        if ($secretKey === '') {
            return null;
        }
        return [
            'secretKey' => $secretKey,
            'webhookSecret' => trim((string)$settings->get('commerce.stripe.webhookSecret', '')),
        ];
    }

    /**
     * Call the REST API (form-encoded, nested fields as a[b][c]). Errors are returned as "_error" (status and Stripe's
     * message), not thrown.
     *
     * @return array<string, mixed>
     */
    private function api(array $config, string $method, string $path, ?array $body = null, string $idempotencyKey = ''): array
    {
        $headers = ['Authorization' => 'Bearer ' . $config['secretKey']];
        if ($idempotencyKey !== '') {
            $headers['Idempotency-Key'] = mb_substr($idempotencyKey, 0, 255);
        }
        $options = ['headers' => $headers, 'http_errors' => false, 'timeout' => 20];
        if ($body !== null) {
            $options['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
            $options['body'] = http_build_query($body, '', '&', PHP_QUERY_RFC1738);
        }
        $response = $this->http->request(self::API . $path, $method, $options);
        $data = json_decode((string)$response->getBody(), true) ?: [];
        if ($response->getStatusCode() >= 400) {
            $message = (string)($data['error']['message'] ?? $data['error']['code'] ?? '');
            $this->logger->warning('Stripe {method} {path}: HTTP {status} {message}', ['method' => $method, 'path' => strtok($path, '?'), 'status' => $response->getStatusCode(), 'message' => $message, 'requestId' => $response->getHeaderLine('Request-Id')]);
            $data['_error'] = $response->getStatusCode() . ' ' . $message;
        }
        return $data;
    }

    /** An id field that may be expanded into an object. */
    private static function id(mixed $value): string
    {
        return is_array($value) ? (string)($value['id'] ?? '') : (string)$value;
    }

    /** Decimal amount → smallest currency unit, as Stripe counts. */
    private static function minor(string $amount, string $currency): int
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true)
            ? (int)bcadd($amount, '0', 0)
            : (int)bcmul($amount, '100', 0);
    }

    private static function major(int $minor, string $currency): string
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true)
            ? bcadd((string)$minor, '0', 2)
            : bcdiv((string)$minor, '100', 2);
    }

    private static function locale(string $language): ?string
    {
        $language = strtolower(substr($language, 0, 2));
        return in_array($language, ['de', 'en', 'fr', 'it', 'nl', 'es', 'pl', 'da', 'sv', 'fi', 'nb', 'pt', 'cs'], true) ? $language : null;
    }
}

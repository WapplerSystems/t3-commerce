<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment\Provider;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Payment\DelayedPaymentProviderInterface;
use WapplerSystems\Commerce\Payment\PaymentRequest;
use WapplerSystems\Commerce\Payment\PaymentResult;
use WapplerSystems\Commerce\Payment\RefundingProviderInterface;
use WapplerSystems\Commerce\Payment\RefundNotice;
use WapplerSystems\Commerce\Payment\RefundResult;
use WapplerSystems\Commerce\Payment\WebhookNotification;
use WapplerSystems\Commerce\Payment\WebhookStatesProviderInterface;

/**
 * Mollie Payments API v2 (hosted checkout). Which methods the customer sees is set in the Mollie dashboard; a payment
 * method of the shop may name Mollie methods ("Zahlarten beim Anbieter", e.g. ideal or bancontact,eps) – one skips
 * Mollie's selection screen, several limit it.
 *
 * - start(): creates a payment for the order total and redirects to its checkout link. The payment id (tr_…) is the
 *   transaction reference.
 * - verify() on return: reads the payment – "paid" only when Mollie says so and amount and currency match.
 * - Webhook: Mollie posts only "id=tr_…", without status and without signature. Nothing in the call is trusted: the
 *   payment is read with the shop's API key, including its refunds and chargebacks, and every state found is reported
 *   (WebhookStatesProviderInterface) – Mollie calls the same webhook for payment, refund and chargeback changes.
 *   Event ids are "<object id>:<status>", so a state is processed once however often Mollie calls.
 * - refund(): refunds (part of) the payment, idempotent per request id (Idempotency-Key); the request id goes into the
 *   refund's metadata so the webhook can tell a refund of the shop from one made in the dashboard.
 *
 * Configuration per site: commerce.mollie.apiKey (better "%env(MOLLIE_API_KEY)%"; test_… = test mode). The webhook URL
 * is sent with every payment (<site base>_commerce/payment/webhook/mollie) – it must be reachable from the internet.
 */
final class MollieProvider implements WebhookStatesProviderInterface, RefundingProviderInterface, DelayedPaymentProviderInterface
{
    public const IDENTIFIER = 'mollie';
    private const API = 'https://api.mollie.com/v2';
    /** currencies Mollie counts without decimals */
    private const ZERO_DECIMAL = ['ISK', 'JPY'];
    /** languages of Mollie's hosted pages, by the shop's language code */
    private const LOCALES = [
        'de' => 'de_DE', 'en' => 'en_US', 'fr' => 'fr_FR', 'nl' => 'nl_NL', 'it' => 'it_IT', 'es' => 'es_ES', 'ca' => 'ca_ES',
        'pt' => 'pt_PT', 'pl' => 'pl_PL', 'cs' => 'cs_CZ', 'sk' => 'sk_SK', 'sl' => 'sl_SI', 'hu' => 'hu_HU', 'da' => 'da_DK',
        'sv' => 'sv_SE', 'fi' => 'fi_FI', 'nb' => 'nb_NO', 'is' => 'is_IS', 'el' => 'el_GR', 'lt' => 'lt_LT', 'lv' => 'lv_LV',
        'tr' => 'tr_TR',
    ];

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
        return 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:paymentmethod.provider.mollie';
    }

    public function isAvailable(string $currency): bool
    {
        if (preg_match('/^[A-Za-z]{3}$/', $currency) !== 1) {
            return false;
        }
        $site = ($GLOBALS['TYPO3_REQUEST'] ?? null)?->getAttribute('site');
        return !$site instanceof Site || $this->apiKey($site) !== '';
    }

    public function initiate(array $order): PaymentResult
    {
        return PaymentResult::failed('online provider');
    }

    public function start(PaymentRequest $request): PaymentResult
    {
        $key = $this->apiKey($this->siteFinder->getSiteByIdentifier((string)$request->order['site']));
        if ($key === '') {
            return PaymentResult::failed('Mollie is not configured (commerce.mollie.apiKey)');
        }
        $methods = $request->providerMethods;
        $payment = $this->api($key, 'POST', '/payments', array_filter([
            'amount' => self::amount($request->amount, $request->currency),
            // one line for the order: the shop has already done the pricing (discounts, shipping, fees)
            'description' => mb_substr($request->orderNumber, 0, 255),
            'redirectUrl' => $request->returnUrl,
            'cancelUrl' => $request->cancelUrl,
            'webhookUrl' => $request->webhookUrl,
            'locale' => self::LOCALES[strtolower(substr($request->language, 0, 2))] ?? null,
            // one method skips Mollie's selection screen, several limit it; none = every method of the dashboard
            'method' => match (count($methods)) {
                0 => null,
                1 => $methods[0],
                default => $methods,
            },
            'metadata' => ['order_number' => $request->orderNumber, 'transaction' => (string)$request->transactionUid],
        ], static fn($value) => $value !== null), 'wsc-order-' . $request->transactionUid);
        $url = (string)($payment['_links']['checkout']['href'] ?? '');
        if (($payment['id'] ?? '') === '' || $url === '') {
            return PaymentResult::failed('Mollie: no payment (' . ($payment['_error'] ?? 'unexpected answer') . ')');
        }
        return PaymentResult::redirect($url, (string)$payment['id']);
    }

    public function verify(array $transaction, ServerRequestInterface $request): string
    {
        $site = $request->getAttribute('site');
        $key = $site instanceof Site ? $this->apiKey($site) : '';
        if ($key === '' || !self::isPaymentId((string)$transaction['reference'])) {
            return 'pending';
        }
        $payment = $this->api($key, 'GET', '/payments/' . rawurlencode((string)$transaction['reference']));
        $status = self::paymentStatus((string)($payment['status'] ?? ''));
        if ($status !== 'paid') {
            return $status === '' ? 'pending' : $status;
        }
        $paid = (array)($payment['amount'] ?? []);
        if (strtoupper((string)($paid['currency'] ?? '')) !== strtoupper((string)$transaction['currency'])
            || bccomp((string)($paid['value'] ?? '-1'), bcadd((string)$transaction['amount'], '0', 2), 2) !== 0) {
            $this->logger->error('Mollie payment {id}: paid {value} {currency}, expected {amount} {expected}', ['id' => $payment['id'] ?? '', 'value' => $paid['value'] ?? '', 'currency' => $paid['currency'] ?? '', 'amount' => $transaction['amount'], 'expected' => $transaction['currency']]);
            return 'failed';
        }
        return 'paid';
    }

    /** Authorized or pending (being processed), or a bank transfer waiting for the money: on its way, not abandoned. */
    public function isProcessing(array $transaction, Site $site): bool
    {
        $key = $this->apiKey($site);
        if ($key === '' || !self::isPaymentId((string)$transaction['reference'])) {
            return false;
        }
        $payment = $this->api($key, 'GET', '/payments/' . rawurlencode((string)$transaction['reference']));
        $status = (string)($payment['status'] ?? '');
        return in_array($status, ['pending', 'authorized'], true) || ($status === 'open' && ($payment['method'] ?? '') === 'banktransfer');
    }

    public function parseWebhook(ServerRequestInterface $request): ?WebhookNotification
    {
        return $this->parseWebhookStates($request)[0] ?? null;
    }

    public function parseWebhookStates(ServerRequestInterface $request): array
    {
        $site = $request->getAttribute('site');
        $key = $site instanceof Site ? $this->apiKey($site) : '';
        if ($key === '') {
            throw new \RuntimeException('Mollie webhook without commerce.mollie.apiKey – cannot read the payment');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            parse_str((string)$request->getBody(), $body);
        }
        $id = (string)($body['id'] ?? '');
        if (!self::isPaymentId($id)) {
            return []; // not a payment of the Payments API (or not Mollie at all): nothing to do, 200
        }
        $payment = $this->api($key, 'GET', '/payments/' . rawurlencode($id) . '?embed=refunds,chargebacks');
        if (isset($payment['_error'])) {
            if (str_starts_with((string)$payment['_error'], '404')) {
                return []; // unknown to this account (a fake call): answer 200, as Mollie recommends
            }
            throw new \RuntimeException('Mollie: payment ' . $id . ' could not be read (' . $payment['_error'] . ')');
        }
        $payload = json_encode(['id' => $id, 'status' => $payment['status'] ?? '', 'amountRefunded' => $payment['amountRefunded'] ?? null, 'amountChargedBack' => $payment['amountChargedBack'] ?? null]) ?: '';
        $notifications = [];
        $status = self::paymentStatus((string)($payment['status'] ?? ''));
        if ($status !== '') {
            $notifications[] = new WebhookNotification($id . ':' . $payment['status'], 'payment.' . $payment['status'], $id, $status, $payload);
        }
        foreach ((array)($payment['_embedded']['refunds'] ?? []) as $refund) {
            $refundStatus = match ((string)($refund['status'] ?? '')) {
                'refunded' => 'refunded',
                'failed', 'canceled' => 'failed',
                default => 'pending', // queued, pending, processing
            };
            $notifications[] = new WebhookNotification(
                $refund['id'] . ':' . ($refund['status'] ?? ''),
                'refund.' . ($refund['status'] ?? ''),
                $id,
                $refundStatus,
                $payload,
                new RefundNotice(
                    (string)$refund['id'],
                    $refundStatus,
                    bcadd((string)($refund['amount']['value'] ?? '0'), '0', 2),
                    strtoupper((string)($refund['amount']['currency'] ?? '')),
                    false,
                    (string)(self::metadata($refund)['request_id'] ?? ''),
                    (int)strtotime((string)($refund['createdAt'] ?? '')),
                ),
            );
        }
        foreach ((array)($payment['_embedded']['chargebacks'] ?? []) as $chargeback) {
            if (($chargeback['reversedAt'] ?? null) !== null) {
                continue; // taken back by the bank: the money stays with the shop
            }
            $notifications[] = new WebhookNotification(
                (string)$chargeback['id'],
                'chargeback',
                $id,
                'refunded',
                $payload,
                new RefundNotice(
                    (string)$chargeback['id'],
                    'refunded',
                    bcadd((string)($chargeback['amount']['value'] ?? '0'), '0', 2),
                    strtoupper((string)($chargeback['amount']['currency'] ?? '')),
                    true,
                    '',
                    (int)strtotime((string)($chargeback['createdAt'] ?? '')),
                ),
            );
        }
        return $notifications;
    }

    public function canRefund(array $order, array $transaction): bool
    {
        return $transaction['status'] === 'paid'
            && self::isPaymentId((string)$transaction['reference'])
            && $this->apiKey($this->siteFinder->getSiteByIdentifier((string)$order['site'])) !== '';
    }

    public function refund(array $order, array $transaction, string $amount, string $currency, string $requestId, string $note): RefundResult
    {
        $key = $this->apiKey($this->siteFinder->getSiteByIdentifier((string)$order['site']));
        if ($key === '') {
            return RefundResult::failed('Mollie is not configured');
        }
        $refund = $this->api($key, 'POST', '/payments/' . rawurlencode((string)$transaction['reference']) . '/refunds', array_filter([
            'amount' => self::amount($amount, $currency),
            'description' => $note !== '' ? mb_substr($note, 0, 255) : null,
            // comes back in the webhook: tells a refund of the shop from one made in the Mollie dashboard
            'metadata' => ['request_id' => $requestId],
        ], static fn($value) => $value !== null), $requestId);
        if (isset($refund['_error'])) {
            return RefundResult::failed('Mollie: ' . $refund['_error']);
        }
        $id = (string)($refund['id'] ?? '');
        return match ((string)($refund['status'] ?? '')) {
            'refunded' => RefundResult::refunded($id),
            'queued', 'pending', 'processing' => RefundResult::pending($id, (string)$refund['status']),
            default => RefundResult::failed('Mollie: refund ' . ($refund['status'] ?? 'without status')),
        };
    }

    /** @return 'paid'|'pending'|'failed'|'' '' = open (nothing happened yet) or unknown */
    private static function paymentStatus(string $status): string
    {
        return match ($status) {
            'paid' => 'paid',
            'pending', 'authorized' => 'pending',
            'canceled', 'expired', 'failed' => 'failed',
            default => '',
        };
    }

    private static function isPaymentId(string $id): bool
    {
        return preg_match('/^tr_[A-Za-z0-9]+$/', $id) === 1;
    }

    /** Metadata comes back as it was sent: an object here, but a string is allowed too. */
    private static function metadata(array $object): array
    {
        $metadata = $object['metadata'] ?? [];
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }
        return is_array($metadata) ? $metadata : [];
    }

    /** @return array{currency: string, value: string} Mollie wants the exact decimals of the currency */
    private static function amount(string $amount, string $currency): array
    {
        $currency = strtoupper($currency);
        return ['currency' => $currency, 'value' => bcadd($amount, '0', in_array($currency, self::ZERO_DECIMAL, true) ? 0 : 2)];
    }

    private function apiKey(Site $site): string
    {
        return trim((string)$site->getSettings()->get('commerce.mollie.apiKey', ''));
    }

    /**
     * Call the REST API (JSON). Errors are returned as "_error" (status and Mollie's detail), not thrown.
     *
     * @return array<string, mixed>
     */
    private function api(string $key, string $method, string $path, ?array $body = null, string $idempotencyKey = ''): array
    {
        $options = ['headers' => ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'], 'http_errors' => false, 'timeout' => 20];
        if ($idempotencyKey !== '') {
            $options['headers']['Idempotency-Key'] = mb_substr($idempotencyKey, 0, 255);
        }
        if ($body !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            $options['body'] = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }
        $response = $this->http->request(self::API . $path, $method, $options);
        $data = json_decode((string)$response->getBody(), true) ?: [];
        if ($response->getStatusCode() >= 400) {
            $message = (string)($data['detail'] ?? $data['title'] ?? '');
            $this->logger->warning('Mollie {method} {path}: HTTP {status} {message}', ['method' => $method, 'path' => strtok($path, '?'), 'status' => $response->getStatusCode(), 'message' => $message]);
            $data['_error'] = $response->getStatusCode() . ' ' . $message;
        }
        return $data;
    }
}

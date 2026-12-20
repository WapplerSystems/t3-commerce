<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment\Provider;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Payment\DelayedPaymentProviderInterface;
use WapplerSystems\Commerce\Payment\OnlinePaymentProviderInterface;
use WapplerSystems\Commerce\Payment\PaymentRequest;
use WapplerSystems\Commerce\Payment\PaymentResult;
use WapplerSystems\Commerce\Payment\PaymentTransactionRepository;
use WapplerSystems\Commerce\Payment\RefundingProviderInterface;
use WapplerSystems\Commerce\Payment\RefundNotice;
use WapplerSystems\Commerce\Payment\RefundResult;
use WapplerSystems\Commerce\Payment\WebhookNotification;

/**
 * Simulated online provider for development and tests: a "hosted payment page" of the shop itself
 * (<site base>_commerce/payment/test/<reference>) with pay / pay without return (webhook only) / fail / cancel.
 * Webhooks are signed with HMAC (encryption key), like real providers do. Refunds: refused when the order e-mail
 * contains "+refundfail", pending with "+refundpending", refunded otherwise.
 *
 * Only available with $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ws_commerce']['testPaymentProvider'] = true –
 * never in production.
 */
final readonly class TestProvider implements OnlinePaymentProviderInterface, RefundingProviderInterface, DelayedPaymentProviderInterface
{
    public const IDENTIFIER = 'test';

    public function __construct(private PaymentTransactionRepository $transactions) {}

    public static function enabled(): bool
    {
        return (bool)($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ws_commerce']['testPaymentProvider'] ?? false);
    }

    public function getIdentifier(): string
    {
        return self::IDENTIFIER;
    }

    public function getLabel(): string
    {
        return 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:paymentmethod.provider.test';
    }

    public function isAvailable(string $currency): bool
    {
        return self::enabled();
    }

    public function initiate(array $order): PaymentResult
    {
        return PaymentResult::failed('online provider');
    }

    public function start(PaymentRequest $request): PaymentResult
    {
        if (!self::enabled()) {
            return PaymentResult::failed('Test provider disabled');
        }
        $reference = 'test_' . bin2hex(random_bytes(10));
        $this->transactions->update($request->transactionUid, ['payload' => json_encode([
            'state' => 'open',
            'returnUrl' => $request->returnUrl,
            'cancelUrl' => $request->cancelUrl,
            'amount' => $request->amount,
            'currency' => $request->currency,
            'orderNumber' => $request->orderNumber,
        ])], time());
        $page = substr($request->returnUrl, 0, (int)strrpos(rtrim($request->returnUrl, '/'), '/return/')) . '/test/' . $reference;
        return PaymentResult::redirect($page, $reference);
    }

    public function verify(array $transaction, ServerRequestInterface $request): string
    {
        return match ($this->payload($transaction)['state'] ?? 'open') {
            'paid' => 'paid',
            'failed' => 'failed',
            default => 'pending',
        };
    }

    /** State "processing": approved by the customer, the money is on its way (like a SEPA debit). */
    public function isProcessing(array $transaction, Site $site): bool
    {
        return ($this->payload($transaction)['state'] ?? '') === 'processing';
    }

    public function parseWebhook(ServerRequestInterface $request): ?WebhookNotification
    {
        $body = (string)$request->getBody();
        if (!hash_equals(self::signature($body), $request->getHeaderLine('X-Test-Signature'))) {
            throw new \RuntimeException('Invalid signature');
        }
        $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        $refund = is_array($data['refund'] ?? null) ? new RefundNotice(
            (string)$data['refund']['reference'],
            (string)$data['status'],
            (string)$data['refund']['amount'],
            (string)$data['refund']['currency'],
            (bool)($data['refund']['reversal'] ?? false),
            (string)($data['refund']['requestId'] ?? ''),
            (int)($data['refund']['createdAt'] ?? 0),
        ) : null;
        return new WebhookNotification((string)$data['id'], (string)$data['type'], (string)$data['reference'], (string)$data['status'], $body, $refund);
    }

    /** The simulated provider-side state change of a payment page button. */
    public function setState(array $transaction, string $state): void
    {
        $payload = $this->payload($transaction);
        $payload['state'] = $state;
        $this->transactions->update((int)$transaction['uid'], ['payload' => json_encode($payload)], time());
    }

    /** @return array<string, mixed> */
    public function payload(array $transaction): array
    {
        return json_decode((string)($transaction['payload'] ?? ''), true) ?: [];
    }

    /** A signed webhook request as the provider would send it. */
    public function webhookRequest(string $url, string $reference, string $status): ServerRequestInterface
    {
        $body = json_encode(['id' => 'evt_' . bin2hex(random_bytes(8)), 'type' => 'payment.' . $status, 'reference' => $reference, 'status' => $status]);
        return (new ServerRequest($url, 'POST'))
            ->withHeader('X-Test-Signature', self::signature($body))
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream($body));
    }

    /**
     * A signed refund webhook (refund or reversal of the sale $reference), as a provider sends it.
     *
     * @param array{reference: string, amount: string, currency: string, reversal?: bool, requestId?: string, createdAt?: int} $refund
     */
    public function refundWebhookRequest(string $url, string $reference, string $status, array $refund): ServerRequestInterface
    {
        $body = json_encode(['id' => 'evt_' . bin2hex(random_bytes(8)), 'type' => 'refund.' . $status, 'reference' => $reference, 'status' => $status, 'refund' => $refund]);
        return (new ServerRequest($url, 'POST'))
            ->withHeader('X-Test-Signature', self::signature($body))
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream($body));
    }

    public static function signature(string $body): string
    {
        return hash_hmac('sha256', $body, 'wsc-test-payment' . ($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? ''));
    }

    public function canRefund(array $order, array $transaction): bool
    {
        return self::enabled() && $transaction['status'] === 'paid';
    }

    public function refund(array $order, array $transaction, string $amount, string $currency, string $requestId, string $note): RefundResult
    {
        if (str_contains((string)$order['email'], '+refundfail')) {
            return RefundResult::failed('Test refund refused');
        }
        $reference = 'test_refund_' . substr(hash('sha256', $requestId), 0, 16);
        return str_contains((string)$order['email'], '+refundpending') ? RefundResult::pending($reference) : RefundResult::refunded($reference);
    }
}

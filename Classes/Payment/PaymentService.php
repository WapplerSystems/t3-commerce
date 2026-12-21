<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Order\Exception\OrderTransitionException;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderWorkflow;

/**
 * Payment of an order, for offline and online providers.
 *
 * Offline (invoice, prepayment, cash): initiate() – usually "pending", the shop books the money later.
 * Online: one transaction row per attempt, PaymentRequest with return/cancel/webhook URLs, redirect to the provider.
 * Return, cancel and webhook end in finishTransaction(): the transaction is finished once (conditional UPDATE), the
 * order's payment status changes through OrderWorkflow (lock, allowed transitions, history, events, mail) – so
 * a return and a webhook arriving at the same time book the payment once.
 */
final readonly class PaymentService
{
    public const PATH = '_commerce/payment/';

    public function __construct(
        private PaymentProviderRegistry $providers,
        private PaymentTransactionRepository $transactions,
        private OrderRepository $orders,
        private OrderWorkflow $workflow,
        private Context $context,
        private LoggerInterface $logger,
        private RefundNoticeHandler $refundNotices,
        private PaymentMethodRepository $paymentMethods,
        private SiteFinder $siteFinder,
    ) {}

    /**
     * Right after the order was stored. $orderToken is the plain access token of the order (confirmation link):
     * the return and cancel URLs carry it, so the customer gets back to the confirmation page.
     */
    public function begin(array $order, Site $site, string $orderToken): PaymentResult
    {
        $providerId = (string)$order['payment_provider'];
        try {
            $provider = $this->providers->get($providerId);
        } catch (\Throwable $e) {
            $this->logger->error('Order {number}: payment provider {provider} missing', ['number' => $order['order_number'], 'provider' => $providerId]);
            return PaymentResult::failed($e->getMessage());
        }
        if (!$provider instanceof OnlinePaymentProviderInterface) {
            try {
                $result = $provider->initiate($order);
            } catch (\Throwable $e) {
                $this->logger->error('Order {number}: payment provider {provider} failed: {message}', ['number' => $order['order_number'], 'provider' => $providerId, 'message' => $e->getMessage()]);
                $result = PaymentResult::failed($e->getMessage());
            }
            if ($result->paymentStatus !== 'pending') {
                $this->applyToOrder((int)$order['uid'], $result->paymentStatus, 'Provider ' . $providerId);
            }
            return $result;
        }
        return $this->startOnline($provider, $order, $site, $orderToken);
    }

    /** The customer is back from the payment page: ask the provider. @return array<string, mixed>|null the order */
    public function handleReturn(string $orderToken, ServerRequestInterface $request): ?array
    {
        $order = $this->orders->findByToken($orderToken);
        $transaction = $order !== null ? $this->transactions->findLatestForOrder((int)$order['uid']) : null;
        if ($order === null || $transaction === null || $transaction['status'] !== 'pending') {
            return $order;
        }
        $provider = $this->online((string)$transaction['provider']);
        if ($provider !== null) {
            try {
                $status = $provider->verify($transaction, $request);
            } catch (\Throwable $e) {
                // the webhook will tell; the confirmation page shows "being checked"
                $this->logger->warning('Order {number}: payment check after return failed: {message}', ['number' => $order['order_number'], 'message' => $e->getMessage()]);
                $status = 'pending';
            }
            $this->finishTransaction($transaction, $status, 'return');
        }
        return $this->orders->findByUid((int)$order['uid']);
    }

    /**
     * Before an unpaid online order expires: ask the provider once more. A lost webhook would otherwise cancel an order
     * the customer has paid, and a SEPA debit still on its way would be canceled after a day.
     *
     * @param array<string, mixed> $order
     * @return 'paid'|'processing'|'unpaid' unpaid = may be canceled
     */
    public function checkBeforeExpiry(array $order): string
    {
        $transaction = $this->transactions->findLatestForOrder((int)$order['uid']);
        $provider = $transaction !== null ? $this->online((string)$transaction['provider']) : null;
        if ($transaction === null || $provider === null || $transaction['status'] !== 'pending') {
            return 'unpaid';
        }
        try {
            $site = $this->siteFinder->getSiteByIdentifier((string)$order['site']);
            $status = $provider->verify($transaction, (new ServerRequest((string)$site->getBase()))->withAttribute('site', $site));
            $this->finishTransaction($transaction, $status, 'expiry check');
            if ((($this->orders->findByUid((int)$order['uid']) ?? [])['payment_status'] ?? '') === 'paid') {
                return 'paid';
            }
            return $status === 'pending' && $provider instanceof DelayedPaymentProviderInterface && $provider->isProcessing($transaction, $site)
                ? 'processing'
                : 'unpaid';
        } catch (\Throwable $e) {
            // provider not reachable: do not cancel on a guess, the next run asks again
            $this->logger->warning('Order {number}: payment check before expiry failed: {message}', ['number' => $order['order_number'], 'message' => $e->getMessage()]);
            return 'processing';
        }
    }

    /** The customer left the payment page with "cancel". @return array<string, mixed>|null the order */
    public function handleCancel(string $orderToken): ?array
    {
        $order = $this->orders->findByToken($orderToken);
        $transaction = $order !== null ? $this->transactions->findLatestForOrder((int)$order['uid']) : null;
        if ($order !== null && $transaction !== null && $transaction['status'] === 'pending') {
            if ($this->transactions->finish((int)$transaction['uid'], 'canceled', 'Canceled by the customer', $this->now())) {
                $this->applyToOrder((int)$order['uid'], 'failed', 'Payment canceled by the customer (' . $transaction['provider'] . ')');
            }
        }
        return $order !== null ? $this->orders->findByUid((int)$order['uid']) : null;
    }

    /**
     * Server-to-server notification. Returns the HTTP status for the provider: 200 processed or ignored (also
     * duplicates), 400 invalid, 404 unknown provider, 503 too early (deliver again – a refund of the shop whose
     * credit memo is not stored yet). Refunds and reversals go to RefundNoticeHandler.
     */
    public function handleWebhook(string $providerId, ServerRequestInterface $request): int
    {
        $provider = $this->online($providerId);
        if ($provider === null) {
            return 404;
        }
        try {
            $notifications = $provider instanceof WebhookStatesProviderInterface
                ? $provider->parseWebhookStates($request)
                : array_filter([$provider->parseWebhook($request)]);
        } catch (\Throwable $e) {
            $this->logger->warning('Payment webhook {provider} refused: {message}', ['provider' => $providerId, 'message' => $e->getMessage()]);
            return 400;
        }
        $answer = 200;
        foreach ($notifications as $notification) {
            // one that came too early is delivered again; the others of the call are kept (event ids skip them then)
            $answer = max($answer, $this->processNotification($providerId, $notification));
        }
        return $answer;
    }

    /** @return int HTTP status for the provider: 200 done (or seen before), 503 deliver again */
    private function processNotification(string $providerId, WebhookNotification $notification): int
    {
        $transaction = $this->transactions->findByReference($providerId, $notification->reference);
        if (!$this->transactions->recordEvent($providerId, $notification, (int)($transaction['uid'] ?? 0), $this->now())) {
            return 200; // seen before
        }
        if ($transaction === null) {
            $this->logger->warning('Payment webhook {provider}: unknown reference {reference}', ['provider' => $providerId, 'reference' => $notification->reference]);
            $this->transactions->markEventProcessed($providerId, $notification->eventId, $this->now(), 'unknown reference');
            return 200;
        }
        if ($notification->refund !== null) {
            if (!$this->refundNotices->apply($transaction, $notification->refund, $this->now())) {
                // the shop's own refund, whose credit memo is still being written: the provider delivers it again
                $this->transactions->forgetEvent($providerId, $notification->eventId);
                return 503;
            }
        } else {
            $this->finishTransaction($transaction, $notification->status, 'webhook ' . $notification->eventType);
        }
        $this->transactions->markEventProcessed($providerId, $notification->eventId, $this->now());
        return 200;
    }

    /**
     * New attempt for an unpaid online order (payment canceled or failed). A still open attempt is checked first:
     * if it was paid meanwhile, there is nothing to do.
     */
    public function retry(string $orderToken, Site $site, ServerRequestInterface $request): PaymentResult
    {
        $order = $this->orders->findByToken($orderToken);
        $provider = $order !== null ? $this->online((string)$order['payment_provider']) : null;
        if ($order === null || $provider === null || !self::canRetry($order)) {
            return PaymentResult::failed('not_retryable');
        }
        $previous = $this->transactions->findLatestForOrder((int)$order['uid']);
        if ($previous !== null && $previous['status'] === 'pending') {
            try {
                $this->finishTransaction($previous, $provider->verify($previous, $request), 'retry check');
            } catch (\Throwable) {
            }
            $order = $this->orders->findByUid((int)$order['uid']) ?? $order;
            if ($order['payment_status'] === 'paid') {
                return PaymentResult::paid();
            }
        }
        return $this->startOnline($provider, $order, $site, $orderToken);
    }

    /** Unpaid (pending or failed), not canceled, paid online. */
    public static function canRetry(array $order): bool
    {
        return in_array($order['payment_status'], ['pending', 'failed'], true) && $order['status'] !== 'canceled';
    }

    public function isOnline(string $providerId): bool
    {
        return $this->online($providerId) !== null;
    }

    public static function url(Site $site, string $action, string $value): string
    {
        return rtrim((string)$site->getBase(), '/') . '/' . self::PATH . $action . '/' . $value;
    }

    private function startOnline(OnlinePaymentProviderInterface $provider, array $order, Site $site, string $orderToken): PaymentResult
    {
        $now = $this->now();
        $transaction = $this->transactions->create($order, $provider->getIdentifier(), $now);
        $language = (int)$order['order_language'];
        try {
            $languageCode = $site->getLanguageById($language)->getLocale()->getLanguageCode();
        } catch (\Throwable) {
            $languageCode = $site->getDefaultLanguage()->getLocale()->getLanguageCode();
        }
        $request = new PaymentRequest(
            $order,
            $transaction,
            bcadd((string)$order['grand_total'], '0', 2),
            (string)$order['currency'],
            (string)$order['order_number'],
            (string)$order['email'],
            $languageCode,
            self::url($site, 'return', $orderToken),
            self::url($site, 'cancel', $orderToken),
            self::url($site, 'webhook', $provider->getIdentifier()),
            $this->paymentMethods->providerMethods((int)($order['payment_method'] ?? 0)),
        );
        try {
            $result = $provider->start($request);
        } catch (\Throwable $e) {
            $this->logger->error('Order {number}: starting the payment at {provider} failed: {message}', ['number' => $order['order_number'], 'provider' => $provider->getIdentifier(), 'message' => $e->getMessage()]);
            $result = PaymentResult::failed($e->getMessage());
        }
        $this->transactions->update($transaction, ['reference' => mb_substr($result->reference, 0, 255)], $now);
        if ($result->paymentStatus !== 'pending' || $result->redirectUrl === null) {
            $this->finishTransaction($this->transactions->findByUid($transaction) ?? [], $result->paymentStatus === 'pending' ? 'failed' : $result->paymentStatus, 'start', $result->message);
        }
        return $result;
    }

    /** @param 'paid'|'pending'|'failed' $status */
    private function finishTransaction(array $transaction, string $status, string $source, string $error = ''): void
    {
        if ($transaction === [] || $status === 'pending') {
            return;
        }
        if (!$this->transactions->finish((int)$transaction['uid'], $status, $error, $this->now())) {
            return; // already final (the other way – return or webhook – was faster)
        }
        $this->applyToOrder(
            (int)$transaction['order_uid'],
            $status,
            sprintf('Online payment %s (%s, %s%s)', $status, $transaction['provider'], $source, $transaction['reference'] !== '' && $transaction['reference'] !== null ? ', ' . $transaction['reference'] : '')
        );
    }

    /** Payment status of the order, through the workflow; a transition that is no longer possible is skipped. */
    private function applyToOrder(int $order, string $status, string $comment): void
    {
        try {
            // "paid": the customer gets the payment confirmation
            $this->workflow->changeBySystem($order, 'payment_status', $status, $comment, $status === 'paid');
        } catch (OrderTransitionException $e) {
            $this->logger->info('Order {order}: payment status {status} not applied ({reason})', ['order' => $order, 'status' => $status, 'reason' => $e->reason]);
        }
    }

    private function online(string $providerId): ?OnlinePaymentProviderInterface
    {
        if (!$this->providers->has($providerId)) {
            return null;
        }
        $provider = $this->providers->get($providerId);
        return $provider instanceof OnlinePaymentProviderInterface ? $provider : null;
    }

    private function now(): int
    {
        return (int)$this->context->getPropertyFromAspect('date', 'timestamp');
    }
}

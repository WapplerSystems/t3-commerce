<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use Psr\Log\LoggerInterface;
use WapplerSystems\Commerce\Refund\Exception\RefundException;

/**
 * Sends the money of a credit memo back through the payment provider of the order. Only for orders paid online by a
 * provider that implements RefundingProviderInterface; the sum of all online refunds never exceeds the paid amount.
 * Every refund is a transaction row of type "refund" (parent_transaction = the sale).
 */
final readonly class OnlineRefundService
{
    public function __construct(
        private PaymentProviderRegistry $providers,
        private PaymentTransactionRepository $transactions,
        private LoggerInterface $logger,
    ) {}

    /**
     * Whether the order can be refunded online, and how much.
     *
     * @return array{provider: string, label: string, transaction: array<string, mixed>, max: string}|null
     */
    public function options(array $order): ?array
    {
        $provider = (string)($order['payment_provider'] ?? '');
        if ($provider === '' || !$this->providers->has($provider)) {
            return null;
        }
        $instance = $this->providers->get($provider);
        $sale = $this->transactions->findPaidSale((int)$order['uid']);
        if (!$instance instanceof RefundingProviderInterface || $sale === null || $sale['provider'] !== $provider) {
            return null;
        }
        try {
            if (!$instance->canRefund($order, $sale)) {
                return null;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Order {number}: online refund not available: {message}', ['number' => $order['order_number'] ?? '', 'message' => $e->getMessage()]);
            return null;
        }
        $max = bcsub(bcadd((string)$sale['amount'], '0', 2), $this->transactions->refundedAmount((int)$sale['uid']), 2);
        if (bccomp($max, '0', 2) <= 0) {
            return null;
        }
        return ['provider' => $provider, 'label' => $instance->getLabel(), 'transaction' => $sale, 'max' => $max];
    }

    /**
     * Refund $amount online. Call it inside the transaction that stores the credit memo: the refund row is written
     * with it, and an exception rolls the credit memo back.
     *
     * @return array{status: string, reference: string, transaction: int}
     * @throws RefundException online_unavailable | online_exceeds | online_failed – no money moved
     */
    public function refund(array $order, string $amount, string $requestId, string $note, int $now): array
    {
        $options = $this->options($order) ?? throw new RefundException('online_unavailable');
        if (bccomp($amount, $options['max'], 2) > 0) {
            throw new RefundException('online_exceeds', [$options['max']]);
        }
        /** @var RefundingProviderInterface $provider */
        $provider = $this->providers->get($options['provider']);
        $sale = $options['transaction'];
        try {
            $result = $provider->refund($order, $sale, $amount, (string)$order['currency'], $requestId, $note);
        } catch (\Throwable $e) {
            $result = RefundResult::failed($e->getMessage());
        }
        if ($result->status === 'failed') {
            $this->logger->error('Order {number}: online refund of {amount} failed: {message}', ['number' => $order['order_number'], 'amount' => $amount, 'message' => $result->message]);
            throw new RefundException('online_failed', [$result->message]);
        }
        $uid = $this->transactions->createRefund($sale, $amount, $result->status, $result->reference, $result->message, json_encode(['request' => $requestId, 'note' => $note]) ?: '', $now);
        $this->logger->info('Order {number}: {amount} refunded online ({status}, {reference})', ['number' => $order['order_number'], 'amount' => $amount, 'status' => $result->status, 'reference' => $result->reference]);
        return ['status' => $result->status, 'reference' => $result->reference, 'transaction' => $uid];
    }
}

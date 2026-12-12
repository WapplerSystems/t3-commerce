<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

/**
 * An online provider that can send money back (Magento: "Refund" online instead of "Refund Offline"). The credit memo
 * calls refund() with its total; the shop stores the answer as a transaction of type "refund" next to the sale.
 */
interface RefundingProviderInterface
{
    /**
     * Whether this paid sale transaction can be refunded online at all (configured, captured, …).
     *
     * @param array<string, mixed> $order order row
     * @param array<string, mixed> $transaction the paid sale transaction (reference = provider id)
     */
    public function canRefund(array $order, array $transaction): bool;

    /**
     * Refund $amount of the sale. Must be idempotent per $requestId: the same id must never move money twice.
     * A refusal of the provider is a RefundResult::failed(), not an exception.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $transaction
     */
    public function refund(array $order, array $transaction, string $amount, string $currency, string $requestId, string $note): RefundResult;
}

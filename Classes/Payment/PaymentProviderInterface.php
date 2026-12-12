<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A way to pay (concept 6). Built in: invoice, prepayment, cash (offline) and a test provider. Online providers
 * (Payrexx, Stripe, …) implement OnlinePaymentProviderInterface, usually in a package of their own.
 * Online refunds: RefundingProviderInterface.
 */
#[AutoconfigureTag(self::TAG)]
interface PaymentProviderInterface
{
    public const TAG = 'ws_commerce.payment_provider';

    /** Value of paymentmethod.provider */
    public function getIdentifier(): string;

    /** Name in the backend selection of payment methods (LLL reference or text) */
    public function getLabel(): string;

    /** Technical availability beyond the conditions of the payment method record (e.g. "only CHF"). */
    public function isAvailable(string $currency): bool;

    /**
     * Called right after the order was stored (inside no transaction).
     *
     * @param array<string, mixed> $order order row
     */
    public function initiate(array $order): PaymentResult;
}

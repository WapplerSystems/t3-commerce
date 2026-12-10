<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A way to pay (concept 6). Built in: invoice, prepayment, cash. Online providers (Payrexx, Stripe, PayPal) come
 * as separate packages; return handling, webhooks and refunds are added to this interface together with the first
 * of them – until then it is @internal and may change.
 *
 * @internal
 */
#[AutoconfigureTag(self::TAG)]
interface PaymentProviderInterface
{
    public const TAG = 'ws_commerce.payment_provider';

    /** Value of paymentmethod.provider */
    public function getIdentifier(): string;

    /** Technical availability beyond the conditions of the payment method record (e.g. "only CHF"). */
    public function isAvailable(string $currency): bool;

    /**
     * Called right after the order was stored (inside no transaction).
     *
     * @param array<string, mixed> $order order row
     */
    public function initiate(array $order): PaymentResult;
}

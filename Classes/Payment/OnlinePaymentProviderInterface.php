<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use Psr\Http\Message\ServerRequestInterface;

/**
 * A payment provider with a hosted payment page (Payrexx, Stripe Checkout, Datatrans, …). The flow:
 *
 * 1. start(): create the payment at the provider, answer with PaymentResult::redirect(url, providerReference).
 *    The PaymentRequest carries the return, cancel and webhook URLs and the amount.
 * 2. The customer pays (or cancels) and comes back to the return or cancel URL. verify() asks the provider for the
 *    real status – the return URL alone proves nothing.
 * 3. The provider also calls the webhook URL (server to server). parseWebhook() checks the signature and says which
 *    transaction has which status; duplicates are recognised by the event id and processed once.
 *
 * The order is stored before the payment; a payment that never arrives leaves the order "pending" until the customer
 * tries again or the order expires (wscommerce:payment:expire).
 */
interface OnlinePaymentProviderInterface extends PaymentProviderInterface
{
    public function start(PaymentRequest $request): PaymentResult;

    /**
     * Status of the transaction at the provider after the customer came back.
     *
     * @param array<string, mixed> $transaction row of tx_wscommerce_payment_transaction (reference = provider id)
     * @return 'paid'|'pending'|'failed'
     */
    public function verify(array $transaction, ServerRequestInterface $request): string;

    /**
     * A webhook call: null if it is not meant for a transaction of ours (ignored with 200),
     * an exception if it is invalid (signature) – answered with 400.
     */
    public function parseWebhook(ServerRequestInterface $request): ?WebhookNotification;
}

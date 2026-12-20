<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

/** What an online provider needs to create a payment. Amount as decimal string with 2 places. */
final readonly class PaymentRequest
{
    /** @param array<string, mixed> $order */
    public function __construct(
        public array $order,
        public int $transactionUid,
        public string $amount,
        public string $currency,
        public string $orderNumber,
        public string $email,
        /** language of the order, e.g. "de" */
        public string $language,
        public string $returnUrl,
        public string $cancelUrl,
        public string $webhookUrl,
        /**
         * Payment methods the provider may offer on its page (e.g. Stripe: card, wero), from the shop's payment method;
         * empty = all the provider has enabled. Lets one provider account back several payment methods in the shop.
         *
         * @var list<string>
         */
        public array $providerMethods = [],
    ) {}
}

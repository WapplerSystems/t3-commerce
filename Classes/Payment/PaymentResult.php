<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

/** What happens after the order is stored: done (offline payment, thank-you page) or a redirect to the provider. */
final readonly class PaymentResult
{
    private function __construct(
        public string $paymentStatus,
        public ?string $redirectUrl = null,
        public string $message = '',
        /** id of the payment at the provider (online providers) */
        public string $reference = '',
    ) {}

    /** Offline payment (invoice, prepayment, cash): nothing to do online, the money comes later. */
    public static function pending(): self
    {
        return new self('pending');
    }

    public static function paid(): self
    {
        return new self('paid');
    }

    public static function redirect(string $url, string $reference = ''): self
    {
        // A redirect without a fragment inherits the one of the request (RFC 9110 10.2.2) – the checkout form posts to
        // "…#commerceCheckout", and hash-routed payment pages (PayPal's pages for eps, Bancontact …) then never load.
        // An empty fragment ends the inheritance.
        return new self('pending', str_contains($url, '#') ? $url : $url . '#', '', $reference);
    }

    public static function failed(string $message): self
    {
        return new self('failed', null, $message);
    }
}

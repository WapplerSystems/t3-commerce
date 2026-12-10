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

    public static function redirect(string $url): self
    {
        return new self('pending', $url);
    }

    public static function failed(string $message): self
    {
        return new self('failed', null, $message);
    }
}

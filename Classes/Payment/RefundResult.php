<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

/** Answer of a provider to a refund: done, accepted but not done yet (e.g. eCheck), or refused. */
final readonly class RefundResult
{
    private function __construct(
        /** 'refunded' | 'pending' | 'failed' */
        public string $status,
        /** id of the refund at the provider */
        public string $reference = '',
        public string $message = '',
    ) {}

    public static function refunded(string $reference): self
    {
        return new self('refunded', $reference);
    }

    public static function pending(string $reference, string $message = ''): self
    {
        return new self('pending', $reference, $message);
    }

    public static function failed(string $message): self
    {
        return new self('failed', '', $message);
    }
}

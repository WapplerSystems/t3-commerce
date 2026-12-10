<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order\Event;

use TYPO3\CMS\Core\Mail\FluidEmail;

/**
 * Before any shop mail is sent (confirmation, shop copy, status mails, downloads, low stock): change recipients, add a
 * BCC or an attachment (e.g. a PDF invoice), add template variables, or skip the mail.
 * Template names: OrderConfirmation, OrderShipped, OrderCanceled, PaymentReceived, DownloadsReady, LowStock.
 */
final class BeforeOrderMailSentEvent
{
    private bool $skipped = false;

    /** @param array<string, mixed> $order the order row (LowStock: only e-mail and language) */
    public function __construct(
        public readonly string $template,
        public readonly FluidEmail $email,
        public readonly array $order,
        public readonly bool $forShop,
    ) {}

    public function skip(): void
    {
        $this->skipped = true;
    }

    public function isSkipped(): bool
    {
        return $this->skipped;
    }
}

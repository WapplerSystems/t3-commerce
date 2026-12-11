<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Quote\Event;

/** A quote request was stored and mailed – hand it to the ERP / CRM to create the offer there. */
final readonly class QuoteRequestedEvent
{
    /** @param array<string, mixed> $quote with "lines" (decoded) */
    public function __construct(public array $quote) {}
}

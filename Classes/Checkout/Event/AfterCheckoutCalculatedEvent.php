<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout\Event;

use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Checkout\CheckoutSummary;

/**
 * The finished checkout calculation (display and placing). For logging or tracking; to change amounts, use the method
 * events, ModifyCartDiscountEvent or ModifyCalculatedPriceEvent – the summary's totals must stay consistent.
 */
final readonly class AfterCheckoutCalculatedEvent
{
    public function __construct(
        public CheckoutSummary $summary,
        public CheckoutData $data,
        public CheckoutSettings $settings,
        public int $feUser,
    ) {}
}

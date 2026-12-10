<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment\Provider;

use WapplerSystems\Commerce\Payment\PaymentProviderInterface;
use WapplerSystems\Commerce\Payment\PaymentResult;

/** Offline: the order is placed, payment status stays "pending" until the shop marks it paid. */
final class InvoiceProvider implements PaymentProviderInterface
{
    public function getIdentifier(): string
    {
        return 'invoice';
    }

    public function getLabel(): string
    {
        return 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:paymentmethod.provider.invoice';
    }

    public function isAvailable(string $currency): bool
    {
        return true;
    }

    public function initiate(array $order): PaymentResult
    {
        return PaymentResult::pending();
    }
}

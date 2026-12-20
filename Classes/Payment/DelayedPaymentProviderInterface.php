<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * An online provider whose payments can be on their way for days after the customer approved them – SEPA debit,
 * bank transfers of local methods, a capture the provider still reviews. Such an order is unpaid but not abandoned:
 * wscommerce:payment:expire leaves it alone while isProcessing() says so; the outcome arrives by webhook.
 */
interface DelayedPaymentProviderInterface
{
    /** @param array<string, mixed> $transaction row of tx_wscommerce_payment_transaction (status pending) */
    public function isProcessing(array $transaction, Site $site): bool;
}

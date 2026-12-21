<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment\Provider;

use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Payment\PaymentProviderInterface;
use WapplerSystems\Commerce\Payment\PaymentResult;
use WapplerSystems\Commerce\Payment\Sepa\SepaSettings;

/**
 * SEPA direct debit collected by the shop itself, without a payment provider: the customer enters account holder and
 * IBAN in the checkout and gives the mandate; the order stays "pending" until the debits are exported for the bank
 * (wscommerce:sepa:export, pain.008) and marked paid. Euro only; offered once creditor id, name and IBAN are set
 * (commerce.sepa.*).
 */
final class SepaDebitProvider implements PaymentProviderInterface
{
    public const IDENTIFIER = 'sepa';

    public function getIdentifier(): string
    {
        return self::IDENTIFIER;
    }

    public function getLabel(): string
    {
        return 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:paymentmethod.provider.sepa';
    }

    public function isAvailable(string $currency): bool
    {
        if (strtoupper($currency) !== 'EUR') {
            return false;
        }
        $site = ($GLOBALS['TYPO3_REQUEST'] ?? null)?->getAttribute('site');
        return !$site instanceof Site || SepaSettings::fromSite($site)->isComplete();
    }

    public function initiate(array $order): PaymentResult
    {
        return PaymentResult::pending();
    }
}

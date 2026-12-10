<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\SysLog\Action\Database as DatabaseAction;
use TYPO3\CMS\Core\SysLog\Error as SystemLogErrorClassification;
use WapplerSystems\Commerce\Shipping\ShippingMethodRepository;

/**
 * Weight rates of a shipping method must be readable – a line the checkout cannot parse would silently fall back to the
 * flat price. An invalid value is not saved; the editor gets an error message with the line format.
 */
final class ShippingMethodDataHandlerHook
{
    private const TABLE = 'tx_wscommerce_domain_model_shippingmethod';

    public function processDatamap_postProcessFieldArray(string $status, string $table, int|string $id, array &$fieldArray, DataHandler $dataHandler): void
    {
        if ($table !== self::TABLE || !array_key_exists('weight_rates', $fieldArray)) {
            return;
        }
        if (ShippingMethodRepository::parseRates((string)$fieldArray['weight_rates']) === null) {
            unset($fieldArray['weight_rates']);
            $dataHandler->log(
                $table,
                is_int($id) ? $id : 0,
                DatabaseAction::UPDATE,
                null,
                SystemLogErrorClassification::USER_ERROR,
                'Weight rates not saved: every line must look like "2 = 9.00" (up to kg = price).',
            );
        }
    }
}

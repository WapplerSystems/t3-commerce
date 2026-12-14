<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\SysLog\Action\Database as DatabaseAction;
use TYPO3\CMS\Core\SysLog\Error as SystemLogErrorClassification;
use WapplerSystems\Commerce\Shipping\ShippingMethodRepository;

/**
 * Weight, volume and order value rates of a shipping method must be readable – a line the checkout cannot parse would silently fall back to the
 * flat price. An invalid value is not saved; the editor gets an error message with the line format.
 */
final class ShippingMethodDataHandlerHook
{
    private const TABLE = 'tx_wscommerce_domain_model_shippingmethod';

    public function processDatamap_postProcessFieldArray(string $status, string $table, int|string $id, array &$fieldArray, DataHandler $dataHandler): void
    {
        if ($table !== self::TABLE) {
            return;
        }
        $fields = [
            'weight_rates' => ['kg', 'Weight rates not saved: every line must look like "2 = 9.00" (up to kg = price).'],
            'volume_rates' => ['m3|m³', 'Volume rates not saved: every line must look like "0.5 = 89.00" (up to m³ = price).'],
            'value_rates' => ['', 'Order value rates not saved: every line must look like "50 = 10.00" (from order value = price).'],
        ];
        foreach ($fields as $field => [$unit, $message]) {
            if (array_key_exists($field, $fieldArray) && ShippingMethodRepository::parseRates((string)$fieldArray[$field], $unit) === null) {
                unset($fieldArray[$field]);
                $dataHandler->log($table, is_int($id) ? $id : 0, DatabaseAction::UPDATE, null, SystemLogErrorClassification::USER_ERROR, $message);
            }
        }
    }
}

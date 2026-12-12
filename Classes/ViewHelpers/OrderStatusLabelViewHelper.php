<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ViewHelpers;

use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;
use WapplerSystems\Commerce\Order\OrderStatusRepository;

/**
 * Label of an order or payment status – built-in ones from the language files, own statuses from their record.
 *
 * mode "backend" (badge), "action" (the step in the status form) or "customer" (account): an own status without a
 * label for customers is shown to them as "processing" – internal steps stay internal.
 *
 *   <commerce:orderStatusLabel value="{order.status}" mode="customer" />
 */
final class OrderStatusLabelViewHelper extends AbstractViewHelper
{
    private const MOD = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:';

    public function initializeArguments(): void
    {
        $this->registerArgument('value', 'string', 'status value', true);
        $this->registerArgument('field', 'string', 'status or payment_status', false, 'status');
        $this->registerArgument('mode', 'string', 'backend, action or customer', false, 'backend');
    }

    public function render(): string
    {
        $value = (string)$this->arguments['value'];
        $field = (string)$this->arguments['field'];
        $mode = (string)$this->arguments['mode'];
        $custom = $field === 'status' ? GeneralUtility::makeInstance(OrderStatusRepository::class)->find($value) : null;
        if ($custom !== null) {
            if ($mode === 'customer') {
                return $custom['frontend_label'] !== ''
                    ? $this->resolve($custom['frontend_label'])
                    : (LocalizationUtility::translate('order.status.processing', 'WsCommerce') ?? 'processing');
            }
            return $this->resolve($custom['label']);
        }
        if ($mode === 'customer') {
            return LocalizationUtility::translate('order.' . $field . '.' . $value, 'WsCommerce') ?? $value;
        }
        $key = $mode === 'action' ? 'action.' . $field . '.' . $value : $field . '.' . $value;
        return ($GLOBALS['LANG'] ?? null)?->sL(self::MOD . $key) ?: $value;
    }

    /** A label may be an LLL reference (translations in a site package). */
    private function resolve(string $label): string
    {
        if (!str_starts_with($label, 'LLL:')) {
            return $label;
        }
        return (($GLOBALS['LANG'] ?? null)?->sL($label) ?: LocalizationUtility::translate($label)) ?: $label;
    }
}

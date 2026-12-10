<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ViewHelpers;

use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * JSON text of a stored record (order snapshot) as array: {order.discounts -> commerce:jsonDecode()}.
 * Invalid or empty JSON gives an empty array.
 */
final class JsonDecodeViewHelper extends AbstractViewHelper
{
    public function initializeArguments(): void
    {
        $this->registerArgument('value', 'string', 'JSON text; default: the tag content');
    }

    public function render(): array
    {
        $value = $this->arguments['value'] ?? $this->renderChildren();
        $decoded = is_string($value) && $value !== '' ? json_decode($value, true) : null;
        return is_array($decoded) ? $decoded : [];
    }
}

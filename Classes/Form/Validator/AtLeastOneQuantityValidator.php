<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Validator;

use TYPO3\CMS\Extbase\Error\Error;
use TYPO3\CMS\Form\Validation\AbstractFormAwareValidator;

/**
 * Form level: at least one of the quantity fields (identifier starts with "prefix") is above 0. The error is attached
 * to the first quantity field, so every form template shows it.
 */
final class AtLeastOneQuantityValidator extends AbstractFormAwareValidator
{
    protected $supportedOptions = [
        'prefix' => ['qty_', 'Identifier prefix of the quantity fields', 'string'],
        'errorMessage' => ['LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:return.error.empty', 'Message', 'string'],
    ];

    protected function isValid(mixed $value): void
    {
        $prefix = (string)$this->options['prefix'];
        $first = null;
        foreach ($this->getSubmittedValues() as $identifier => $quantity) {
            if (!str_starts_with((string)$identifier, $prefix)) {
                continue;
            }
            $first ??= (string)$identifier;
            if ((int)$quantity > 0) {
                return;
            }
        }
        if ($first !== null) {
            $this->result->forProperty($first)->addError(new Error($this->resolveErrorMessage(), 1765960001));
        }
    }
}

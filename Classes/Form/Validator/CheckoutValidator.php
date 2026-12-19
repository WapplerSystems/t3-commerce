<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Validator;

use TYPO3\CMS\Extbase\Error\Error;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use TYPO3\CMS\Form\Validation\AbstractFormAwareValidator;
use WapplerSystems\Commerce\Checkout\CheckoutSubmission;

/**
 * Form level validator of the checkout: cart, methods, coupon and countries (CheckoutSubmission). Errors go to the
 * field they belong to; cart problems to the form (error summary above the form).
 */
final class CheckoutValidator extends AbstractFormAwareValidator
{
    public function __construct(private readonly CheckoutSubmission $submission) {}

    protected function isValid(mixed $value): void
    {
        $request = $this->formRuntime->getRequest();
        $result = $this->submission->evaluate($this->getSubmittedValues(), $request, $this->formRuntime->getFormDefinition());
        // "Next" to the review page is no order: the price check (what was shown is what is paid) belongs to the order
        // button. The review page is rendered with the new totals and remembered as shown.
        if ($this->formRuntime->getCurrentPage() !== null && ($result['errors']['']['key'] ?? '') === 'checkout.error.cart.changed') {
            unset($result['errors']['']);
        }
        foreach ($result['errors'] as $field => $error) {
            $message = LocalizationUtility::translate($error['key'], 'WsCommerce', $error['arguments']) ?? $error['key'];
            $target = $field === '' ? $this->result : $this->result->forProperty($field);
            $target->addError(new Error($message, 1765960101));
        }
    }
}

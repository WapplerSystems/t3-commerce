<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Factory;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Checkout form. Context (CheckoutController): values (identifier => default value), countries (code => name),
 * shippingMethods / paymentMethods (uid => [title, description, price], the available ones), currency, freeLabel, needsShipping, needsShippingAddress,
 * termsLabel (with link, optional), requiredFields / optionalFields / hiddenFields
 * (identifiers from the site settings), recalculateName (request argument of the "recalculate" buttons).
 */
#[Autoconfigure(public: true, shared: false)]
class CheckoutFormFactory extends AbstractCommerceFormFactory
{
    /** cannot be hidden or made optional: without them no order */
    private const ESSENTIAL = ['email', 'billing_first_name', 'billing_last_name', 'billing_country', 'shipping_method', 'payment_method', 'terms'];

    protected function getFormType(): string
    {
        return 'checkout';
    }

    protected function extend(array $configuration, array $context, ?ServerRequestInterface $request): array
    {
        $values = is_array($context['values'] ?? null) ? $context['values'] : [];
        $countries = is_array($context['countries'] ?? null) ? $context['countries'] : [];
        $shippingMethods = is_array($context['shippingMethods'] ?? null) ? $context['shippingMethods'] : [];
        $paymentMethods = is_array($context['paymentMethods'] ?? null) ? $context['paymentMethods'] : [];

        // what the cart does not need
        $remove = [];
        if (!($context['needsShipping'] ?? true)) {
            $remove[] = 'shipping_method';
        }
        if (!($context['needsShippingAddress'] ?? true)) {
            array_push($remove, 'shipping_same', 'shipping');
        }
        // address book: only for customer accounts with addresses; saving only for customer accounts
        if (($context['addressBook'] ?? []) === []) {
            array_push($remove, 'billing_book', 'shipping_book');
        }
        if (!($context['loggedIn'] ?? false)) {
            $remove[] = 'save_addresses';
        }
        if (!($context['cartReminder'] ?? false)) {
            $remove[] = 'cart_reminder';
        }
        // the mandate fields only while a SEPA direct debit method is selected
        if ((string)($context['sepaMandateLabel'] ?? '') === '') {
            $remove[] = 'sepa';
        }
        // state / province only where a delivery country has them (USA, Canada)
        if (array_intersect(array_map('strval', array_keys($countries)), \WapplerSystems\Commerce\Address\Regions::countries()) === []) {
            array_push($remove, 'billing_region', 'shipping_region');
        }
        if ((bool)($context['singlePage'] ?? false)) {
            $configuration = self::onePage($configuration);
        }
        if ((bool)($context['editItems'] ?? false) && isset($configuration['renderables'][0]['renderables'])) {
            // the items first, after the hidden "recalculate" (Enter in a field recalculates instead of ordering)
            $first = $configuration['renderables'][0]['renderables'];
            $at = ($first[0]['type'] ?? '') === 'CommerceRecalculate' ? 1 : 0;
            array_splice($first, $at, 0, [[
                'type' => 'CommerceItems',
                'identifier' => 'cart_items',
                'label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:checkout.items',
                'properties' => [
                    'items' => $context['items'] ?? [],
                    'subtotal' => (string)($context['itemsSubtotal'] ?? '0'),
                    'currency' => (string)($context['currency'] ?? ''),
                    'argumentName' => (string)($context['recalculateName'] ?? ''),
                ],
            ]]);
            $configuration['renderables'][0]['renderables'] = $first;
        }
        foreach ((array)($context['hiddenFields'] ?? []) as $identifier) {
            if (!in_array($identifier, self::ESSENTIAL, true)) {
                $remove[] = (string)$identifier;
            }
        }
        foreach (array_unique($remove) as $identifier) {
            $configuration = self::changeElement($configuration, $identifier, static fn() => null);
        }
        // a fieldset whose fields are all hidden goes too
        foreach (['business', 'contact'] as $fieldset) {
            $configuration = self::changeElement($configuration, $fieldset, static fn(array $element) => ($element['renderables'] ?? []) === [] ? null : $element);
        }

        $required = array_map('strval', (array)($context['requiredFields'] ?? []));
        $optional = array_diff(array_map('strval', (array)($context['optionalFields'] ?? [])), self::ESSENTIAL);
        $recalculateName = (string)($context['recalculateName'] ?? '');
        $currency = (string)($context['currency'] ?? '');
        $freeLabel = (string)($context['freeLabel'] ?? '');
        $couponMessage = (string)($context['couponMessage'] ?? '');
        $belowMinimum = (bool)($context['belowMinimum'] ?? false);
        $addressBook = is_array($context['addressBook'] ?? null) ? $context['addressBook'] : [];
        $termsLabel = (string)($context['termsLabel'] ?? '');
        $sepaMandateLabel = (string)($context['sepaMandateLabel'] ?? '');
        $review = is_array($context['review'] ?? null) ? $context['review'] : [];

        return self::walk($configuration, static function (array $element) use ($review, $values, $countries, $shippingMethods, $paymentMethods, $required, $optional, $recalculateName, $termsLabel, $sepaMandateLabel, $currency, $freeLabel, $couponMessage, $belowMinimum, $addressBook): array {
            $identifier = (string)($element['identifier'] ?? '');
            if (array_key_exists($identifier, $values) && !in_array($element['type'] ?? '', ['Fieldset', 'CommerceDetails', 'CommerceFieldset'], true)) {
                $element['defaultValue'] = $values[$identifier];
            }
            switch ($identifier) {
                case 'cart_reminder':
                    // never pre-checked: the consent is the customer's own click
                    $element['defaultValue'] = !empty($values['cart_reminder']) ? 1 : null;
                    break;
                case 'billing_book':
                case 'shipping_book':
                    $element['properties']['options'] = $addressBook;
                    $element['defaultValue'] = '';
                    break;
                case 'billing_country':
                case 'shipping_country':
                    $element['properties']['options'] = $countries;
                    break;
                case 'shipping_method':
                case 'payment_method':
                    $methods = $identifier === 'shipping_method' ? $shippingMethods : $paymentMethods;
                    $element['properties']['options'] = array_map(static fn(array $m) => (string)$m['title'], $methods);
                    $element['properties']['descriptions'] = array_map(static fn(array $m) => (string)($m['description'] ?? ''), $methods);
                    $element['properties']['prices'] = array_map(static fn(array $m) => (string)($m['price'] ?? '0'), $methods);
                    $element['properties']['currency'] = $currency;
                    $element['properties']['freeLabel'] = $identifier === 'shipping_method' ? $freeLabel : '';
                    break;
                case 'coupon':
                    // state of the entered code after the last recalculation ("applied" / why not)
                    if ($couponMessage !== '') {
                        $element['properties']['elementDescription'] = $couponMessage;
                    }
                    break;
                case 'terms':
                    if ($termsLabel !== '') {
                        $element['label'] = $termsLabel;
                    }
                    break;
                case 'sepa_mandate':
                    // never pre-checked: the mandate is the customer's own click, for every order
                    $element['label'] = $sepaMandateLabel;
                    $element['defaultValue'] = null;
                    break;
            }
            if (($element['type'] ?? '') === 'CommerceDetails') {
                // open when one of its fields has a value (entered before, or coming back with an error)
                foreach ($element['renderables'] ?? [] as $child) {
                    if ((string)($values[$child['identifier'] ?? ''] ?? '') !== '') {
                        $element['properties']['open'] = true;
                    }
                }
            }
            if (($element['type'] ?? '') === 'CommerceReview') {
                $element['properties']['review'] = $review;
            }
            if (($element['type'] ?? '') === 'CommerceCoupon') {
                $element['properties']['argumentName'] = $recalculateName;
            }
            if (($element['type'] ?? '') === 'CommerceRecalculate') {
                $element['properties']['argumentName'] = $recalculateName;
                // below the minimum order value: checkout.js disables the order button (the validator refuses anyway)
                $element['properties']['belowMinimum'] = $belowMinimum;
            }
            $validators = $element['validators'] ?? [];
            $hasNotEmpty = in_array('NotEmpty', array_column($validators, 'identifier'), true);
            if (in_array($identifier, $required, true) && !$hasNotEmpty) {
                $validators[] = ['identifier' => 'NotEmpty'];
            } elseif (in_array($identifier, $optional, true) && $hasNotEmpty) {
                $validators = array_values(array_filter($validators, static fn(array $v) => ($v['identifier'] ?? '') !== 'NotEmpty'));
            }
            if ($validators !== []) {
                $element['validators'] = $validators;
            }
            return $element;
        });
    }

    /**
     * @param array<string, mixed> $element
     * @param callable(array<string, mixed>): array<string, mixed> $callback
     */
    /**
     * One page: the elements of the following pages (terms, own fields) go below those of the first, the review
     * element is left out – the order button stands directly under the entries.
     */
    private static function onePage(array $configuration): array
    {
        $pages = array_values((array)($configuration['renderables'] ?? []));
        if (count($pages) < 2) {
            return $configuration;
        }
        $first = array_shift($pages);
        foreach ($pages as $page) {
            foreach ((array)($page['renderables'] ?? []) as $element) {
                if (($element['type'] ?? '') !== 'CommerceReview') {
                    $first['renderables'][] = $element;
                }
            }
        }
        unset($first['renderingOptions']['nextButtonLabel']);
        $configuration['renderables'] = [$first];
        return $configuration;
    }

    protected function afterModify(array $configuration, array $context): array
    {
        $values = is_array($context['values'] ?? null) ? $context['values'] : [];
        $review = is_array($context['review'] ?? null) ? $context['review'] : null;
        $additional = $review !== null ? self::additionalFields($configuration, (array)($review['values'] ?? $values)) : [];
        $locked = array_map('strval', (array)($context['lockedFields'] ?? []));
        return self::walk($configuration, static function (array $element) use ($values, $review, $additional, $locked): array {
            $identifier = (string)($element['identifier'] ?? '');
            if (array_key_exists($identifier, $locked)) {
                // locked by a listener: shown, not changeable (the server takes the locked value anyway)
                $element['defaultValue'] = $locked[$identifier];
                $element['properties']['fluidAdditionalAttributes']['aria-readonly'] = 'true';
                $element['properties']['fluidAdditionalAttributes']['data-wsc-locked'] = '1';
                if (isset($element['properties']['options']) && is_array($element['properties']['options'])) {
                    // a select has no readonly: it only offers the locked option
                    $options = $element['properties']['options'];
                    $element['properties']['options'] = [$locked[$identifier] => (string)($options[$locked[$identifier]] ?? $locked[$identifier])];
                    unset($element['properties']['prependOptionLabel']);
                } else {
                    $element['properties']['fluidAdditionalAttributes']['readonly'] = 'readonly';
                }
                $values[$identifier] = $locked[$identifier];
            }
            // fields of listeners: the entered value comes back (review page → "change details", form errors)
            if ($identifier !== '' && array_key_exists($identifier, $values)
                && !in_array($element['type'] ?? '', \WapplerSystems\Commerce\Checkout\CheckoutFormValues::NO_VALUE_TYPES, true)) {
                $element['defaultValue'] = $values[$identifier];
            }
            if ($review !== null && ($element['type'] ?? '') === 'CommerceReview') {
                // fields added by the integrator, as the order will store them (label + value, option labels)
                $element['properties']['review']['additionalFields'] = $additional;
            }
            return $element;
        });
    }

    /** @return list<array{label: string, value: string, type?: string}> */
    private static function additionalFields(array $element, array $values): array
    {
        $result = [];
        foreach ((array)($element['renderables'] ?? []) as $child) {
            $identifier = (string)($child['identifier'] ?? '');
            $type = (string)($child['type'] ?? '');
            if ($identifier !== '' && !in_array($type, \WapplerSystems\Commerce\Checkout\CheckoutFormValues::NO_VALUE_TYPES, true)
                && !\WapplerSystems\Commerce\Checkout\CheckoutFormValues::isKnown($identifier)) {
                $value = $values[$identifier] ?? '';
                $options = (array)($child['properties']['options'] ?? []);
                $value = is_array($value)
                    ? implode(', ', array_map(static fn($v) => (string)($options[$v] ?? $v), $value))
                    : (is_scalar($value) ? (string)($options[(string)$value] ?? $value) : '');
                if (trim($value) !== '' && !($type === 'Checkbox' && $value === '0')) {
                    $label = (string)($child['label'] ?? '');
                    if (str_starts_with($label, 'LLL:')) {
                        $label = (string)(\TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate($label) ?? $label);
                    }
                    $result[] = ['label' => $label, 'value' => $value] + ($type === 'Checkbox' ? ['type' => 'checkbox'] : []);
                }
            }
            array_push($result, ...self::additionalFields($child, $values));
        }
        return $result;
    }

    private static function walk(array $element, callable $callback): array
    {
        if (isset($element['renderables']) && is_array($element['renderables'])) {
            $element['renderables'] = array_map(static fn(array $child) => self::walk($callback($child), $callback), $element['renderables']);
        }
        return $element;
    }
}

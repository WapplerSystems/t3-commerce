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
    private static function walk(array $element, callable $callback): array
    {
        if (isset($element['renderables']) && is_array($element['renderables'])) {
            $element['renderables'] = array_map(static fn(array $child) => self::walk($callback($child), $callback), $element['renderables']);
        }
        return $element;
    }
}

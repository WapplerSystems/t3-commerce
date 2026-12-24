<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout;

use TYPO3\CMS\Form\Domain\Model\FormDefinition;
use TYPO3\CMS\Form\Domain\Model\FormElements\FormElementInterface;

/**
 * The checkout form (EXT:form) and CheckoutData: element identifiers ↔ the nested checkout data. Address fields are
 * "billing_<field>" / "shipping_<field>". Values of elements the shop does not know (added by the integrator) become
 * additional fields of the order, with their label.
 */
final class CheckoutFormValues
{
    public const SCALARS = [
        'email', 'phone', 'shipping_same', 'shipping_method', 'payment_method', 'comment', 'terms', 'coupon',
        'buyer_reference', 'buyer_vat_id', 'sepa_account_holder', 'sepa_iban', 'sepa_mandate',
    ];
    /** form-internal values that are neither checkout data nor additional fields */
    public const INTERNAL = ['billing_book', 'shipping_book', 'save_addresses', 'cart_reminder', 'cart_quantities', 'cart_remove', 'cart_discard'];
    /** element types without a value of their own */
    public const NO_VALUE_TYPES = ['Page', 'SummaryPage', 'Fieldset', 'GridRow', 'GridColumn', 'StaticText', 'ContentElement', 'Honeypot', 'Hidden', 'CommerceRecalculate', 'CommerceDetails', 'CommerceFieldset', 'CommerceReview', 'CommerceItems'];

    /** @return array<string, mixed> identifier => value (for defaultValue) */
    public static function fromData(CheckoutData $data): array
    {
        $values = [
            'email' => $data->email,
            'phone' => $data->phone,
            'shipping_same' => $data->shippingSame ? 1 : 0,
            'shipping_method' => $data->shippingMethod > 0 ? (string)$data->shippingMethod : '',
            'payment_method' => $data->paymentMethod > 0 ? (string)$data->paymentMethod : '',
            'comment' => $data->comment,
            'coupon' => $data->coupon,
            'buyer_reference' => $data->buyerReference,
            'buyer_vat_id' => $data->buyerVatId,
            'sepa_account_holder' => $data->sepaAccountHolder,
            'sepa_iban' => $data->sepaIban,
        ];
        foreach (CheckoutData::ADDRESS_FIELDS as $field) {
            $values['billing_' . $field] = (string)($data->billing[$field] ?? '');
            $values['shipping_' . $field] = (string)($data->shipping[$field] ?? '');
        }
        foreach ($data->additionalFields as $field) {
            $values[$field['identifier']] = $field['value'];
        }
        return $values;
    }

    /**
     * Submitted values (flat, by identifier) as checkout data. With the form definition, unknown elements become
     * additional fields (label from the element); without it they are dropped.
     *
     * @param array<string, mixed> $values
     */
    public static function toData(array $values, ?FormDefinition $form = null): CheckoutData
    {
        $input = [];
        foreach (self::SCALARS as $key) {
            $input[$key] = $values[$key] ?? '';
        }
        foreach (CheckoutData::ADDRESS_FIELDS as $field) {
            $input['billing'][$field] = $values['billing_' . $field] ?? '';
            $input['shipping'][$field] = $values['shipping_' . $field] ?? '';
        }
        // a checkbox the form did not show (downloads only) counts as "same address"
        $input['shipping_same'] = !array_key_exists('shipping_same', $values) || (bool)$values['shipping_same'];
        if ($form !== null) {
            $input['additional_fields'] = self::additional($values, $form);
        }
        return CheckoutData::fromArray($input);
    }

    public static function isKnown(string $identifier): bool
    {
        if (in_array($identifier, self::SCALARS, true) || in_array($identifier, self::INTERNAL, true)) {
            return true;
        }
        foreach (CheckoutData::ADDRESS_FIELDS as $field) {
            if ($identifier === 'billing_' . $field || $identifier === 'shipping_' . $field) {
                return true;
            }
        }
        return false;
    }

    /**
     * Additional fields with a value. Empty ones are left out (an unticked checkbox, an optional field left blank); a
     * ticked checkbox is value "1" with type "checkbox", which the templates show as "yes".
     *
     * @return list<array{identifier: string, label: string, value: string, type?: string}>
     */
    private static function additional(array $values, FormDefinition $form): array
    {
        $result = [];
        foreach ($form->getRenderablesRecursively() as $element) {
            if (!$element instanceof FormElementInterface || !$element->isEnabled() || in_array($element->getType(), self::NO_VALUE_TYPES, true)) {
                continue;
            }
            $identifier = $element->getIdentifier();
            if (self::isKnown($identifier) || !array_key_exists($identifier, $values)) {
                continue;
            }
            $value = $values[$identifier];
            // option keys of select/radio/multi fields: what code reads (the label is for people and may be translated)
            $raw = null;
            if (is_array($value)) {
                $options = $element->getProperties()['options'] ?? [];
                $raw = implode(',', array_map('strval', $value));
                $value = implode(', ', array_map(static fn($v) => (string)($options[$v] ?? $v), $value));
            } elseif (is_bool($value)) {
                $value = $value ? '1' : '0';
            } elseif ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d');
            } elseif (!is_scalar($value)) {
                continue;
            } else {
                $options = $element->getProperties()['options'] ?? [];
                if (is_array($options) && isset($options[(string)$value])) {
                    $raw = (string)$value;
                    $value = (string)$options[(string)$value];
                } else {
                    $value = (string)$value;
                }
            }
            $checkbox = $element->getType() === 'Checkbox';
            if ($checkbox) {
                $value = $value !== '' && $value !== '0' ? '1' : '';
            }
            if (trim($value) === '') {
                continue;
            }
            $result[] = ['identifier' => $identifier, 'label' => (string)$element->getLabel(), 'value' => $value]
                + ($raw !== null && $raw !== $value ? ['raw' => $raw] : [])
                + ($checkbox ? ['type' => 'checkbox'] : []);
        }
        return $result;
    }
}

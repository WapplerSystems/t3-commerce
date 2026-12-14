<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Factory;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Add-to-cart form of a product with custom options. Context (ProductOptionsController): product (uid), variants
 * (uid => label, purchasable ones), downloadLinks (list of [uid, title, optional, surcharge label]), customOptions
 * (option rows with values, surcharge labels added), cartUrl, redirect, flashQueue.
 *
 * Custom option types → elements: field → Text, area → Textarea, date → Date, dropdown → SingleSelect,
 * radio → RadioButton, checkbox / multiple → MultiCheckbox, file → a hint (uploads are not supported in the cart).
 */
#[Autoconfigure(public: true, shared: false)]
class ProductOptionsFormFactory extends AbstractCommerceFormFactory
{
    public const OPTION_PREFIX = 'option_';

    protected function getFormType(): string
    {
        return 'productOptions';
    }

    protected function extend(array $configuration, array $context, ?ServerRequestInterface $request): array
    {
        $elements = [];
        $variants = is_array($context['variants'] ?? null) ? $context['variants'] : [];
        if ($variants !== []) {
            $elements[] = [
                'type' => 'SingleSelect',
                'identifier' => 'variant',
                'label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:cart.form.variant',
                'properties' => ['options' => $variants, 'prependOptionLabel' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:cart.form.choose'],
                'validators' => [['identifier' => 'NotEmpty']],
            ];
        }
        $optionalLinks = [];
        $includedLinks = [];
        foreach ((array)($context['downloadLinks'] ?? []) as $link) {
            if ($link['optional']) {
                $optionalLinks[(string)$link['uid']] = trim($link['title'] . ' ' . $link['surcharge']);
            } else {
                $includedLinks[] = $link['title'];
            }
        }
        if ($includedLinks !== []) {
            $elements[] = [
                'type' => 'StaticText',
                'identifier' => 'links_included',
                'label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:cart.downloads',
                'properties' => ['text' => '✓ ' . implode(', ', $includedLinks)],
            ];
        }
        if ($optionalLinks !== []) {
            $elements[] = [
                'type' => 'MultiCheckbox',
                'identifier' => 'links',
                'label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:cart.downloads',
                'properties' => ['options' => $optionalLinks],
                // without included links at least one must be chosen
                'validators' => $includedLinks === [] ? [['identifier' => 'NotEmpty']] : [],
            ];
        }
        foreach ((array)($context['customOptions'] ?? []) as $option) {
            $element = $this->optionElement($option);
            if ($element !== null) {
                $elements[] = $element;
            }
        }
        $configuration = self::changeElement($configuration, 'choices', static function (array $fieldset) use ($elements): ?array {
            if ($elements === []) {
                return null;
            }
            $fieldset['renderables'] = [...$elements, ...($fieldset['renderables'] ?? [])];
            return $fieldset;
        });
        // quantity limits of the product (SaleQuantity): start value, min/max/step and the range check
        $limits = is_array($context['quantityLimits'] ?? null) ? $context['quantityLimits'] : null;
        if ($limits === null) {
            return $configuration;
        }
        return self::changeElement($configuration, 'quantity', static function (array $field) use ($limits): array {
            $max = (int)$limits['max'] > 0 ? (int)$limits['max'] : 9999;
            $field['defaultValue'] = (string)$limits['min'];
            $field['properties']['fluidAdditionalAttributes']['min'] = (string)$limits['min'];
            $field['properties']['fluidAdditionalAttributes']['max'] = (string)$max;
            $field['properties']['fluidAdditionalAttributes']['step'] = (string)$limits['step'];
            foreach ($field['validators'] ?? [] as $i => $validator) {
                if (($validator['identifier'] ?? '') === 'NumberRange') {
                    $field['validators'][$i]['options'] = ['minimum' => (int)$limits['min'], 'maximum' => $max];
                }
            }
            if (!empty($limits['hint'])) {
                $field['properties']['elementDescription'] = (string)$limits['hint'];
            }
            return $field;
        });
    }

    private function optionElement(array $option): ?array
    {
        $identifier = self::OPTION_PREFIX . (int)$option['uid'];
        $label = trim($option['title'] . ' ' . ($option['surcharge'] ?? ''));
        $required = (bool)$option['is_required'];
        $validators = $required ? [['identifier' => 'NotEmpty']] : [];
        $values = [];
        foreach ($option['values'] ?? [] as $value) {
            $values[(string)$value['uid']] = trim($value['title'] . ' ' . ($value['surcharge'] ?? ''));
        }
        $max = (int)$option['max_characters'];
        return match ((string)$option['input_type']) {
            'field', 'area' => [
                'type' => $option['input_type'] === 'area' ? 'Textarea' : 'Text',
                'identifier' => $identifier,
                'label' => $label,
                'properties' => ['fluidAdditionalAttributes' => ['maxlength' => (string)($max > 0 ? $max : ($option['input_type'] === 'area' ? 10000 : 255))]],
                'validators' => [...$validators, ['identifier' => 'StringLength', 'options' => ['maximum' => $max > 0 ? $max : ($option['input_type'] === 'area' ? 10000 : 255)]]],
            ],
            'date' => ['type' => 'Date', 'identifier' => $identifier, 'label' => $label, 'validators' => $validators],
            'dropdown' => [
                'type' => 'SingleSelect',
                'identifier' => $identifier,
                'label' => $label,
                'properties' => [
                    'options' => $values,
                    'prependOptionLabel' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:cart.form.' . ($required ? 'choose' : 'none'),
                ],
                'validators' => $validators,
            ],
            'radio' => ['type' => 'RadioButton', 'identifier' => $identifier, 'label' => $label, 'properties' => ['options' => $values], 'validators' => $validators],
            'checkbox', 'multiple' => ['type' => 'MultiCheckbox', 'identifier' => $identifier, 'label' => $label, 'properties' => ['options' => $values], 'validators' => $validators],
            'file' => [
                'type' => 'StaticText',
                'identifier' => $identifier,
                'label' => $label,
                'properties' => ['text' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:cart.form.fileLater'],
            ],
            default => null,
        };
    }
}

<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Factory;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Return request in the customer account. Context (AccountController): order (uid), items (order item uid =>
 * [title, sku, max]), reasons (key => label), redirect (URL after the request), flashQueue.
 *
 * Adds one quantity field "qty_<order item uid>" per returnable item to the fieldset "items" (0 … pieces left) and the
 * reasons to the select "reason".
 */
#[Autoconfigure(public: true, shared: false)]
class ReturnFormFactory extends AbstractCommerceFormFactory
{
    public const QUANTITY_PREFIX = 'qty_';

    protected function getFormType(): string
    {
        return 'return';
    }

    protected function extend(array $configuration, array $context, ?ServerRequestInterface $request): array
    {
        $fields = [];
        foreach ($context['items'] ?? [] as $itemUid => $item) {
            $max = (int)$item['max'];
            $fields[] = [
                'type' => 'Number',
                'identifier' => self::QUANTITY_PREFIX . (int)$itemUid,
                'label' => (string)$item['title'],
                'defaultValue' => '0',
                'properties' => [
                    'elementDescription' => (string)$item['description'],
                    'fluidAdditionalAttributes' => ['min' => '0', 'max' => (string)$max, 'step' => '1', 'inputmode' => 'numeric'],
                ],
                'validators' => [
                    ['identifier' => 'Integer'],
                    ['identifier' => 'NumberRange', 'options' => ['minimum' => 0, 'maximum' => $max]],
                ],
            ];
        }
        $configuration = self::changeElement($configuration, 'items', static function (array $fieldset) use ($fields): array {
            $fieldset['renderables'] = [...$fields, ...($fieldset['renderables'] ?? [])];
            return $fieldset;
        });
        $reasons = is_array($context['reasons'] ?? null) ? $context['reasons'] : [];
        return self::changeElement($configuration, 'reason', static function (array $select) use ($reasons): array {
            $select['properties']['options'] = $reasons + ($select['properties']['options'] ?? []);
            return $select;
        });
    }
}

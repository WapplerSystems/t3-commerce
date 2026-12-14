<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion\Condition;

/**
 * The condition trees of a cart rule (Magento: "Conditions" and "Actions – apply to items matching"), stored as JSON
 * in `conditions` / `actions`. The backend editor (rule-conditions.js) writes the same structure:
 *
 *   group:     {type: group, aggregator: all|any, value: bool, conditions: [...]}
 *   cart:      {type: cart, attribute, operator, value}             – subtotal, qty, weight, country, zip, methods,
 *                                                                    customer_orders / customer_revenue (earlier orders)
 *   found:     {type: found, value: bool, aggregator, conditions}  – an item (not) in the cart with these conditions
 *   subselect: {type: subselect, attribute: qty|row_total, operator, value, aggregator, conditions}
 *   product:   {type: product, attribute, operator, value}          – category, sku, type, price, qty, row_total, attr:<uid>
 *
 * normalize() is the only way in: it drops what is not allowed at its place, so the evaluator can trust the shape.
 * Values stay strings; lists are comma-separated.
 */
final class ConditionTree
{
    public const MODE_CART = 'cart';
    public const MODE_ACTIONS = 'actions';

    public const CART_ATTRIBUTES = ['subtotal', 'qty', 'weight', 'country', 'zip', 'shipping_method', 'payment_method', 'customer_orders', 'customer_revenue'];
    public const PRODUCT_ATTRIBUTES = ['category', 'sku', 'type', 'price', 'qty', 'row_total'];
    public const SUBSELECT_ATTRIBUTES = ['qty', 'row_total'];

    public const NUMBER_OPERATORS = ['==', '!=', '>=', '<=', '>', '<'];
    public const TEXT_OPERATORS = ['==', '!=', 'contains', '!contains', 'starts'];
    public const LIST_OPERATORS = ['in', '!in'];

    private const MAX_DEPTH = 8;
    private const MAX_NODES = 200;

    /**
     * @return array<string, mixed>|null the cleaned root group, null = no conditions (always true)
     */
    public static function normalize(mixed $input, string $mode): ?array
    {
        if (is_string($input)) {
            $input = trim($input) === '' ? null : json_decode($input, true);
        }
        if (!is_array($input)) {
            return null;
        }
        $count = 0;
        $root = self::group($input, $mode === self::MODE_ACTIONS ? 'product' : 'cart', 0, $count);
        return $root === null || $root['conditions'] === [] ? null : $root;
    }

    /** JSON for the database ('' = none). */
    public static function toJson(?array $tree): string
    {
        return $tree === null ? '' : (string)json_encode($tree, JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param 'cart'|'product' $scope what leaves the group may hold
     * @return array<string, mixed>|null
     */
    private static function group(array $node, string $scope, int $depth, int &$count): ?array
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        return [
            'type' => 'group',
            'aggregator' => ($node['aggregator'] ?? 'all') === 'any' ? 'any' : 'all',
            'value' => ($node['value'] ?? true) !== false,
            'conditions' => self::children($node['conditions'] ?? [], $scope, $depth, $count),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function children(mixed $children, string $scope, int $depth, int &$count): array
    {
        $result = [];
        foreach (is_array($children) ? $children : [] as $child) {
            if (!is_array($child) || ++$count > self::MAX_NODES) {
                continue;
            }
            $clean = match ((string)($child['type'] ?? '')) {
                // an empty nested group says nothing (it would always hold): dropped
                'group' => ($group = self::group($child, $scope, $depth + 1, $count)) !== null && $group['conditions'] !== [] ? $group : null,
                'cart' => $scope === 'cart' ? self::leaf($child, 'cart') : null,
                'product' => $scope === 'product' ? self::leaf($child, 'product') : null,
                'found' => $scope === 'cart' ? self::found($child, $depth, $count) : null,
                'subselect' => $scope === 'cart' ? self::subselect($child, $depth, $count) : null,
                default => null,
            };
            if ($clean !== null) {
                $result[] = $clean;
            }
        }
        return $result;
    }

    private static function found(array $node, int $depth, int &$count): ?array
    {
        $group = self::group($node, 'product', $depth + 1, $count);
        return $group === null ? null : ['type' => 'found', 'value' => ($node['value'] ?? true) !== false, 'aggregator' => $group['aggregator'], 'conditions' => $group['conditions']];
    }

    private static function subselect(array $node, int $depth, int &$count): ?array
    {
        $attribute = (string)($node['attribute'] ?? '');
        $operator = (string)($node['operator'] ?? '');
        $value = self::number($node['value'] ?? '');
        $group = self::group($node, 'product', $depth + 1, $count);
        if (!in_array($attribute, self::SUBSELECT_ATTRIBUTES, true) || !in_array($operator, self::NUMBER_OPERATORS, true) || $value === null || $group === null) {
            return null;
        }
        return ['type' => 'subselect', 'attribute' => $attribute, 'operator' => $operator, 'value' => $value, 'aggregator' => $group['aggregator'], 'conditions' => $group['conditions']];
    }

    private static function leaf(array $node, string $type): ?array
    {
        $attribute = (string)($node['attribute'] ?? '');
        $operator = (string)($node['operator'] ?? '');
        $value = trim((string)(is_scalar($node['value'] ?? null) ? $node['value'] : ''));
        $kind = self::kind($type, $attribute);
        if ($kind === null) {
            return null;
        }
        $operators = match ($kind) {
            'number' => self::NUMBER_OPERATORS,
            'text' => self::TEXT_OPERATORS,
            'list' => self::LIST_OPERATORS,
            'boolean' => ['=='],
            // attr:<uid>: kind known only from the attribute definition – the evaluator compares by the actual value
            default => array_values(array_unique([...self::NUMBER_OPERATORS, ...self::TEXT_OPERATORS, ...self::LIST_OPERATORS])),
        };
        if (!in_array($operator, $operators, true)) {
            return null;
        }
        if ($kind === 'number') {
            $value = self::number($value);
            if ($value === null) {
                return null;
            }
        } elseif ($kind === 'list') {
            $value = implode(',', array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), static fn(string $v) => $v !== ''))));
        } elseif ($kind === 'boolean') {
            $value = $value === '0' ? '0' : '1';
        }
        return ['type' => $type, 'attribute' => $attribute, 'operator' => $operator, 'value' => mb_substr($value, 0, 2000)];
    }

    /**
     * Kind of an attribute (decides operators and comparison). Product attributes `attr:<uid>`: list for option
     * attributes, number for numeric ones, boolean, else text – resolved by the evaluator; here every attr is accepted
     * with any operator of the four kinds, the evaluator compares by the actual value.
     */
    public static function kind(string $type, string $attribute): ?string
    {
        if ($type === 'cart') {
            return match ($attribute) {
                'subtotal', 'qty', 'weight', 'customer_orders', 'customer_revenue' => 'number',
                'zip' => 'text',
                'country', 'shipping_method', 'payment_method' => 'list',
                default => null,
            };
        }
        if (preg_match('/^attr:[1-9]\d*$/', $attribute) === 1) {
            return 'any';
        }
        return match ($attribute) {
            'price', 'qty', 'row_total' => 'number',
            'sku' => 'text',
            'category', 'type' => 'list',
            default => null,
        };
    }

    private static function number(mixed $value): ?string
    {
        $value = str_replace(',', '.', trim((string)(is_scalar($value) ? $value : '')));
        return preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', $value) === 1 ? $value : null;
    }
}

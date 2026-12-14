<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Magento;

use WapplerSystems\Commerce\Promotion\Condition\ConditionTree;

/**
 * Magento price rules (conditions_serialized / actions_serialized, JSON since Magento 2.2) → the condition trees of
 * the shop (Promotion\Condition\ConditionTree), which follow Magento's structure:
 *
 *   SalesRule\…\Combine / Product\Combine → group      Product\Found → found       Product\Subselect → subselect
 *   SalesRule\…\Address (base_subtotal, total_qty, weight, country_id, postcode, shipping/payment_method) → cart leaf
 *   SalesRule\…\Product / CatalogRule\…\Product (category_ids, sku, quote_item_qty/price/row_total, attribute codes)
 *     → product leaf
 *
 * Category ids, attribute codes and option values go through the callbacks (the ids of this shop). What cannot be
 * translated is dropped and listed in skipped() – a rule without the condition applies more widely, so the importer
 * reports it.
 */
final class MagentoRuleConverter
{
    private const OPERATORS = ['==' => '==', '!=' => '!=', '>=' => '>=', '<=' => '<=', '>' => '>', '<' => '<', '{}' => 'contains', '!{}' => '!contains', '()' => 'in', '!()' => '!in'];
    private const ADDRESS = ['base_subtotal' => 'subtotal', 'base_subtotal_with_discount' => 'subtotal', 'total_qty' => 'qty', 'weight' => 'weight', 'country_id' => 'country', 'postcode' => 'zip', 'shipping_method' => 'shipping_method', 'payment_method' => 'payment_method'];
    private const ITEM = ['quote_item_qty' => 'qty', 'quote_item_price' => 'price', 'quote_item_row_total' => 'row_total', 'base_row_total' => 'row_total', 'qty' => 'qty'];

    /** @var list<string> */
    private array $skipped = [];

    /**
     * @param \Closure(string): list<int> $categories category ids of a Magento value: ids or "url_key=…" entries
     * @param \Closure(string): ?int $attribute uid of the attribute with this code (null = unknown)
     * @param \Closure(int, string): string $option option uid for a Magento option label (or the value unchanged)
     */
    public function __construct(
        private readonly \Closure $categories,
        private readonly \Closure $attribute,
        private readonly \Closure $option,
    ) {}

    /**
     * The JSON of the Magento sample data uses placeholders like %url_key=pants-women,url_key=pants-men% instead of
     * category ids; they become a quoted list the category callback resolves.
     */
    public static function decode(string $serialized): ?array
    {
        $json = preg_replace_callback('/%([^%"]+)%/', static fn(array $m) => json_encode($m[1]), $serialized);
        $data = json_decode((string)$json, true);
        return is_array($data) ? $data : null;
    }

    /** "Conditions" of a cart rule → cart tree (null = none). */
    public function cartConditions(string $serialized): ?array
    {
        $data = self::decode($serialized);
        return $data === null ? null : ConditionTree::normalize($this->node($data, 'cart'), ConditionTree::MODE_CART);
    }

    /** "Actions – apply to items matching" of a cart rule → product tree (null = all items). */
    public function cartActions(string $serialized): ?array
    {
        $data = self::decode($serialized);
        return $data === null ? null : ConditionTree::normalize($this->node($data, 'product'), ConditionTree::MODE_ACTIONS);
    }

    /**
     * Conditions of a catalog rule → the categories / SKUs of the rule (catalog rules select products by those) and a
     * product tree for anything else.
     *
     * @return array{categories: list<int>, skus: list<string>}
     */
    public function catalogSelection(string $serialized): array
    {
        $result = ['categories' => [], 'skus' => []];
        foreach ((self::decode($serialized) ?? [])['conditions'] ?? [] as $leaf) {
            $operator = (string)($leaf['operator'] ?? '');
            if (($leaf['attribute'] ?? '') === 'category_ids' && in_array($operator, ['==', '()'], true)) {
                $result['categories'] = [...$result['categories'], ...($this->categories)((string)$leaf['value'])];
            } elseif (($leaf['attribute'] ?? '') === 'sku' && in_array($operator, ['==', '()'], true)) {
                $result['skus'] = [...$result['skus'], ...array_map('trim', explode(',', (string)$leaf['value']))];
            } else {
                $this->skipped[] = 'catalog condition ' . ($leaf['attribute'] ?? '?') . ' ' . $operator;
            }
        }
        return $result;
    }

    /** Magento action → [action_type, discount] of the shop. Catalog: by_percent, by_fixed, to_percent, to_fixed. */
    public static function action(string $simpleAction, string $amount, bool $catalog): array
    {
        $amount = is_numeric($amount) ? $amount : '0';
        return match ($simpleAction) {
            'by_fixed' => [$catalog ? 'fixed' : 'fixed_item', $amount],
            'cart_fixed' => ['fixed', $amount],
            'buy_x_get_y' => ['buy_x_get_y', $amount],
            // "to percent": the price becomes x % of the original → x off of 100
            'to_percent' => ['percent', bcsub('100', $amount, 4)],
            'to_fixed' => ['fixed_price', $amount],
            default => ['percent', $amount],
        };
    }

    /** Magento simple_free_shipping (1 = matching items, 2 = whole shipment) → the shop's free_shipping (1 = whole, 2 = matching). */
    public static function freeShipping(string $value): int
    {
        return match ($value) {
            '1' => 2,
            '2' => 1,
            default => 0,
        };
    }

    /** @return list<string> conditions that could not be translated */
    public function skipped(): array
    {
        return $this->skipped;
    }

    /** @param 'cart'|'product' $scope */
    private function node(array $node, string $scope): ?array
    {
        $type = (string)($node['type'] ?? '');
        $short = substr($type, (int)strrpos($type, '\\') + 1);
        $children = static fn(self $self, array $nodes, string $scope): array => array_values(array_filter(array_map(static fn($n) => is_array($n) ? $self->node($n, $scope) : null, $nodes)));
        return match (true) {
            $short === 'Combine' => ['type' => 'group', 'aggregator' => $node['aggregator'] ?? 'all', 'value' => (string)($node['value'] ?? '1') !== '0', 'conditions' => $children($this, $node['conditions'] ?? [], $scope)],
            $short === 'Found' => ['type' => 'found', 'aggregator' => $node['aggregator'] ?? 'all', 'value' => (string)($node['value'] ?? '1') !== '0', 'conditions' => $children($this, $node['conditions'] ?? [], 'product')],
            $short === 'Subselect' => $this->subselect($node, $children($this, $node['conditions'] ?? [], 'product')),
            $short === 'Address' => $this->address($node),
            $short === 'Product' => $this->product($node),
            default => $this->skip('condition type ' . $type),
        };
    }

    private function subselect(array $node, array $conditions): ?array
    {
        $attribute = self::ITEM[(string)($node['attribute'] ?? '')] ?? null;
        $operator = self::OPERATORS[(string)($node['operator'] ?? '')] ?? null;
        if ($attribute === null || $operator === null) {
            return $this->skip('subselect ' . ($node['attribute'] ?? '?'));
        }
        return ['type' => 'subselect', 'attribute' => $attribute, 'operator' => $operator, 'value' => (string)$node['value'], 'aggregator' => $node['aggregator'] ?? 'all', 'conditions' => $conditions];
    }

    private function address(array $node): ?array
    {
        $attribute = self::ADDRESS[(string)($node['attribute'] ?? '')] ?? null;
        $operator = self::OPERATORS[(string)($node['operator'] ?? '')] ?? null;
        if ($attribute === null || $operator === null) {
            return $this->skip('cart condition ' . ($node['attribute'] ?? '?'));
        }
        $value = is_array($node['value'] ?? null) ? implode(',', $node['value']) : (string)($node['value'] ?? '');
        return ['type' => 'cart', 'attribute' => $attribute, 'operator' => $operator, 'value' => $value];
    }

    private function product(array $node): ?array
    {
        $code = (string)($node['attribute'] ?? '');
        $operator = self::OPERATORS[(string)($node['operator'] ?? '')] ?? null;
        $value = is_array($node['value'] ?? null) ? implode(',', $node['value']) : (string)($node['value'] ?? '');
        if ($operator === null) {
            return $this->skip('product condition ' . $code . ' ' . ($node['operator'] ?? ''));
        }
        if ($code === 'category_ids') {
            // one category with "==" is "in" that category
            return ['type' => 'product', 'attribute' => 'category', 'operator' => $operator === '!=' ? '!in' : ($operator === '==' ? 'in' : $operator), 'value' => implode(',', ($this->categories)($value))];
        }
        if ($code === 'sku') {
            return ['type' => 'product', 'attribute' => 'sku', 'operator' => $operator, 'value' => $value];
        }
        if (isset(self::ITEM[$code])) {
            return ['type' => 'product', 'attribute' => self::ITEM[$code], 'operator' => $operator, 'value' => $value];
        }
        $uid = ($this->attribute)($code);
        if ($uid === null) {
            return $this->skip('product attribute ' . $code);
        }
        $value = implode(',', array_map(fn(string $v) => ($this->option)($uid, trim($v)), explode(',', $value)));
        return ['type' => 'product', 'attribute' => 'attr:' . $uid, 'operator' => $operator, 'value' => $value];
    }

    private function skip(string $what): null
    {
        $this->skipped[] = $what;
        return null;
    }
}

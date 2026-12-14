<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion\Condition;

use WapplerSystems\Commerce\Cart\View\CartLineView;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Promotion\ProductFactsProvider;
use WapplerSystems\Commerce\Shipping\Shipment;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Evaluates the condition trees of a cart rule (shape guaranteed by ConditionTree::normalize). Semantics as in
 * Magento: a group holds when all/any of its children evaluate to its value (true or false); an empty group holds.
 * "found" holds when an item with the inner conditions is (not) in the cart; "subselect" sums qty or row total of the
 * matching items and compares. A product condition on a variant also sees its parent (type, SKU, categories,
 * attribute values the variant does not set itself).
 */
final class ConditionEvaluator
{
    /** @var array<int, array<int, mixed>> product uid => attribute uid => value (variant over parent) */
    private array $attributeValues = [];

    public function __construct(
        private readonly ProductFactsProvider $facts,
        private readonly ProductRowRepository $products,
        private readonly ValueRepository $values,
        private readonly \WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository $attributeDefinitions,
        private readonly CustomerHistory $history,
    ) {}

    /** @param list<CartLineView> $lines */
    public function matchesCart(?array $tree, array $lines, Amount $subtotal, CartRuleContext $context): bool
    {
        if ($tree === null) {
            return true;
        }
        $cart = [
            'subtotal' => $subtotal->toDecimalString(2),
            'qty' => (string)array_sum(array_map(static fn(CartLineView $l) => $l->quantity, $lines)),
            'weight' => Shipment::fromLines($lines)->weight(),
            'country' => [$context->country],
            'zip' => [$context->zip],
            'shipping_method' => [(string)$context->shippingMethod],
            'payment_method' => [(string)$context->paymentMethod],
        ];
        // earlier orders only when a condition asks (one query per customer and request)
        $cart['customer_orders'] = fn(): string => (string)$this->history->stats($context->feUser, $context->email, $context->site)['orders'];
        $cart['customer_revenue'] = fn(): string => $this->history->stats($context->feUser, $context->email, $context->site)['revenue'];
        return $this->group($tree, fn(array $node) => $this->cartNode($node, $cart, $lines));
    }

    /** Actions tree: does this line get the rule's discount? null = every line. */
    public function matchesLine(?array $tree, CartLineView $line): bool
    {
        return $tree === null || $this->productGroup($tree, $line);
    }

    /** @param callable(array): bool $child */
    private function group(array $group, callable $child): bool
    {
        $wanted = (bool)$group['value'];
        foreach ($group['conditions'] as $node) {
            $hit = $child($node) === $wanted;
            if ($group['aggregator'] === 'any' && $hit) {
                return true;
            }
            if ($group['aggregator'] === 'all' && !$hit) {
                return false;
            }
        }
        return $group['aggregator'] === 'all' || $group['conditions'] === [];
    }

    /**
     * @param array<string, string|list<string>|\Closure> $cart
     * @param list<CartLineView> $lines
     */
    private function cartNode(array $node, array $cart, array $lines): bool
    {
        switch ($node['type']) {
            case 'group':
                return $this->group($node, fn(array $n) => $this->cartNode($n, $cart, $lines));
            case 'cart':
                $kind = ConditionTree::kind('cart', $node['attribute']);
                $actual = $cart[$node['attribute']];
                return $this->compare($kind, $actual instanceof \Closure ? $actual() : $actual, $node['operator'], $node['value']);
            case 'found':
                $inner = ['type' => 'group', 'aggregator' => $node['aggregator'], 'value' => true, 'conditions' => $node['conditions']];
                $found = false;
                foreach ($lines as $line) {
                    if ($this->productGroup($inner, $line)) {
                        $found = true;
                        break;
                    }
                }
                return $found === (bool)$node['value'];
            case 'subselect':
                $inner = ['type' => 'group', 'aggregator' => $node['aggregator'], 'value' => true, 'conditions' => $node['conditions']];
                $sum = '0';
                foreach ($lines as $line) {
                    if ($this->productGroup($inner, $line)) {
                        $sum = bcadd($sum, $node['attribute'] === 'qty' ? (string)$line->quantity : $line->rowTotal, 2);
                    }
                }
                return $this->compare('number', $sum, $node['operator'], $node['value']);
        }
        return false;
    }

    private function productGroup(array $group, CartLineView $line): bool
    {
        return $this->group($group, fn(array $n) => $n['type'] === 'group' ? $this->productGroup($n, $line) : $this->productLeaf($n, $line));
    }

    private function productLeaf(array $node, CartLineView $line): bool
    {
        $attribute = $node['attribute'];
        if (str_starts_with($attribute, 'attr:')) {
            $uid = (int)substr($attribute, 5);
            return $this->compareAttribute($uid, $this->attributeValue($line, $uid), $node['operator'], $node['value']);
        }
        $facts = $this->lineFacts($line);
        $actual = match ($attribute) {
            'category' => array_map('strval', $facts->categories),
            'sku' => $facts->skus,
            'type' => $facts->types,
            'price' => $line->unitPrice,
            'qty' => (string)$line->quantity,
            'row_total' => $line->rowTotal,
            default => null,
        };
        return $actual !== null && $this->compare(ConditionTree::kind('product', $attribute), $actual, $node['operator'], $node['value']);
    }

    /** @param string|list<string> $actual */
    private function compare(?string $kind, string|array $actual, string $operator, string $expected): bool
    {
        if ($kind === 'number') {
            $cmp = bccomp(is_array($actual) ? (string)($actual[0] ?? '0') : $actual, $expected, 6);
            return match ($operator) {
                '==' => $cmp === 0, '!=' => $cmp !== 0, '>=' => $cmp >= 0, '<=' => $cmp <= 0, '>' => $cmp > 0, '<' => $cmp < 0,
                default => false,
            };
        }
        $actual = array_values(array_filter(array_map(static fn($v) => mb_strtolower(trim((string)$v)), (array)$actual), static fn(string $v) => $v !== ''));
        if ($kind === 'list') {
            $wanted = array_map(static fn(string $v) => mb_strtolower($v), explode(',', $expected));
            $hit = array_intersect($actual, $wanted) !== [];
            return $operator === '!in' ? !$hit : $hit;
        }
        // text: positive operators need one matching value, negative ones none (a variant has two SKUs)
        $expected = mb_strtolower($expected);
        $test = static fn(string $v): bool => match ($operator) {
            '==', '!=' => $v === $expected,
            'contains', '!contains' => $expected !== '' && str_contains($v, $expected),
            'starts' => $expected !== '' && str_starts_with($v, $expected),
            default => false,
        };
        $any = array_filter($actual, $test) !== [];
        return in_array($operator, ['!=', '!contains'], true) ? !$any : $any;
    }

    /** Attribute condition: the kind follows the attribute (options, flag, number, text); no value = not met, except for negations. */
    private function compareAttribute(int $attribute, mixed $value, string $operator, string $expected): bool
    {
        $negative = in_array($operator, ['!=', '!contains', '!in'], true);
        if ($value === null || $value === [] || $value === '') {
            return $negative;
        }
        if (is_bool($value)) {
            $equal = ($value ? '1' : '0') === ($expected === '0' ? '0' : '1');
            return $operator === '!=' ? !$equal : $equal;
        }
        if (is_array($value) || ($this->isOptionAttribute($attribute) && is_int($value))) {
            $list = array_map('strval', (array)$value);
            return $this->compare('list', $list, in_array($operator, ['!in', '!='], true) ? '!in' : 'in', $expected);
        }
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d');
        }
        $value = (string)$value;
        if (in_array($operator, ConditionTree::NUMBER_OPERATORS, true) && !in_array($operator, ['==', '!='], true)
            || (in_array($operator, ['==', '!='], true) && is_numeric($value) && is_numeric($expected))) {
            return is_numeric($value) && is_numeric($expected) && $this->compare('number', $value, $operator, $expected);
        }
        if (in_array($operator, ConditionTree::LIST_OPERATORS, true)) {
            return $this->compare('list', [$value], $operator, $expected);
        }
        return $this->compare('text', [$value], $operator, $expected);
    }

    private function isOptionAttribute(int $attribute): bool
    {
        try {
            return $this->attributeDefinitions->get($attribute)->backendType === \WapplerSystems\Commerce\Attribute\BackendType::Option;
        } catch (\Throwable) {
            return false;
        }
    }

    private function attributeValue(CartLineView $line, int $attribute): mixed
    {
        $uid = $line->productUid;
        if (!isset($this->attributeValues[$uid])) {
            $uids = array_values(array_filter([$uid, $line->parentUid]));
            $all = $this->values->findForProducts($uids, 0, '');
            $this->attributeValues[$uid] = ($all[$uid] ?? []) + ($line->parentUid > 0 ? ($all[$line->parentUid] ?? []) : []);
        }
        return $this->attributeValues[$uid][$attribute] ?? null;
    }

    private function lineFacts(CartLineView $line): \WapplerSystems\Commerce\Promotion\ProductFacts
    {
        $row = $this->products->findByUid($line->productUid, false) ?? ['uid' => $line->productUid, 'parent' => $line->parentUid, 'product_type' => $line->productType, 'sku' => $line->sku];
        return $this->facts->forProduct($row);
    }
}

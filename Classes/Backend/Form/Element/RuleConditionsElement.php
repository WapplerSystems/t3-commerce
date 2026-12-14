<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Backend\Form\Element;

use TYPO3\CMS\Backend\Form\Element\AbstractFormElement;
use TYPO3\CMS\Core\Country\CountryProvider;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Page\JavaScriptModuleInstruction;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;
use WapplerSystems\Commerce\Promotion\Condition\ConditionTree;

/**
 * Form element of the condition trees of a cart rule (renderType "wscommerceRuleConditions", config "conditionMode":
 * cart | actions). Renders a hidden field with the tree JSON and the choices the editor offers (countries, methods of
 * the rule's folder, categories, product types, attributes); rule-conditions.js builds the tree UI from them. All
 * labels go to the browser as data and are set with textContent there.
 */
final class RuleConditionsElement extends AbstractFormElement
{
    private const LL = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_be.xlf:conditions.';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly CountryProvider $countryProvider,
        private readonly ProductTypeRegistry $productTypes,
    ) {}

    public function render(): array
    {
        $result = $this->initializeResultArray();
        $parameterArray = $this->data['parameterArray'];
        $config = $parameterArray['fieldConf']['config'];
        $mode = ($config['conditionMode'] ?? '') === ConditionTree::MODE_ACTIONS ? ConditionTree::MODE_ACTIONS : ConditionTree::MODE_CART;
        $value = $parameterArray['itemFormElValue'];
        $tree = ConditionTree::normalize(is_array($value) ? $value : (string)$value, $mode);
        $pid = (int)($this->data['effectivePid'] ?? 0);

        $container = sprintf(
            '<div class="formengine-field-item t3js-formengine-field-item"><div class="form-control-wrap" data-wsc-conditions="" data-mode="%s" data-options="%s" data-labels="%s">'
            . '<input type="hidden" data-wsc-conditions-value="" name="%s" value="%s" data-formengine-input-name="%s" /></div></div>',
            htmlspecialchars($mode),
            htmlspecialchars((string)json_encode($this->options($pid, $mode), JSON_UNESCAPED_UNICODE)),
            htmlspecialchars((string)json_encode($this->labels(), JSON_UNESCAPED_UNICODE)),
            htmlspecialchars($parameterArray['itemFormElName']),
            htmlspecialchars(ConditionTree::toJson($tree)),
            htmlspecialchars($parameterArray['itemFormElName']),
        );
        $fieldInformation = $this->renderFieldInformation();
        $result = $this->mergeChildReturnIntoExistingResult($result, $fieldInformation, false);
        // several controls, no single input: legend + description like the core's multi-control elements
        $result['html'] = $this->wrapWithFieldsetAndLegend($fieldInformation['html'] . $container);
        $result['javaScriptModules'][] = JavaScriptModuleInstruction::create('@wapplersystems/commerce/rule-conditions.js');
        $result['stylesheetFiles'][] = 'EXT:ws_commerce/Resources/Public/Css/rule-conditions.css';
        return $result;
    }

    /** @return array<string, mixed> */
    private function options(int $pid, string $mode): array
    {
        $ll = fn(string $key): string => $this->lang()->sL(self::LL . $key);
        $operators = [
            'number' => array_map(fn(string $op) => ['value' => $op, 'label' => $ll('op.' . self::opKey($op))], ConditionTree::NUMBER_OPERATORS),
            'text' => array_map(fn(string $op) => ['value' => $op, 'label' => $ll('op.' . self::opKey($op))], ConditionTree::TEXT_OPERATORS),
            'list' => array_map(fn(string $op) => ['value' => $op, 'label' => $ll('op.' . self::opKey($op))], ConditionTree::LIST_OPERATORS),
            'boolean' => [['value' => '==', 'label' => $ll('op.eq')]],
        ];
        $products = [
            ['value' => 'category', 'label' => $ll('product.category'), 'kind' => 'list', 'choices' => $this->categories()],
            ['value' => 'sku', 'label' => $ll('product.sku'), 'kind' => 'text'],
            ['value' => 'type', 'label' => $ll('product.type'), 'kind' => 'list', 'choices' => $this->productTypes()],
            ['value' => 'price', 'label' => $ll('product.price'), 'kind' => 'number'],
            ['value' => 'qty', 'label' => $ll('product.qty'), 'kind' => 'number'],
            ['value' => 'row_total', 'label' => $ll('product.row_total'), 'kind' => 'number'],
            ...$this->attributes(),
        ];
        $options = ['productAttributes' => $products, 'operators' => $operators];
        if ($mode === ConditionTree::MODE_CART) {
            $options['cartAttributes'] = [
                ['value' => 'subtotal', 'label' => $ll('cart.subtotal'), 'kind' => 'number'],
                ['value' => 'qty', 'label' => $ll('cart.qty'), 'kind' => 'number'],
                ['value' => 'weight', 'label' => $ll('cart.weight'), 'kind' => 'number'],
                ['value' => 'country', 'label' => $ll('cart.country'), 'kind' => 'list', 'choices' => $this->countries()],
                ['value' => 'zip', 'label' => $ll('cart.zip'), 'kind' => 'text'],
                ['value' => 'shipping_method', 'label' => $ll('cart.shipping_method'), 'kind' => 'list', 'choices' => $this->methods('tx_wscommerce_domain_model_shippingmethod', $pid)],
                ['value' => 'payment_method', 'label' => $ll('cart.payment_method'), 'kind' => 'list', 'choices' => $this->methods('tx_wscommerce_domain_model_paymentmethod', $pid)],
                ['value' => 'customer_orders', 'label' => $ll('cart.customer_orders'), 'kind' => 'number'],
                ['value' => 'customer_revenue', 'label' => $ll('cart.customer_revenue'), 'kind' => 'number'],
            ];
            $options['subselectAttributes'] = [
                ['value' => 'qty', 'label' => $ll('subselect.qty')],
                ['value' => 'row_total', 'label' => $ll('subselect.row_total')],
            ];
        }
        return $options;
    }

    /** @return array<string, string> */
    private function labels(): array
    {
        $keys = ['if', 'all', 'any', 'ofTheseConditions', 'true', 'false', 'found', 'notFound', 'itemFoundPrefix', 'itemFoundSuffix',
            'subselectPrefix', 'subselectMiddle', 'add', 'addGroup', 'addFound', 'addSubselect', 'cartGroup', 'productGroup', 'remove',
            'yes', 'no', 'unknown', 'empty', 'emptyActions', 'value', 'operator', 'attribute', 'combination', 'result'];
        $labels = [];
        foreach ($keys as $key) {
            $labels[$key] = $this->lang()->sL(self::LL . 'label.' . $key);
        }
        return $labels;
    }

    /** @return list<array{value: string, label: string}> */
    private function countries(): array
    {
        $choices = [];
        foreach ($this->countryProvider->getAll() as $country) {
            $choices[] = ['value' => $country->getAlpha2IsoCode(), 'label' => $this->lang()->sL($country->getLocalizedNameLabel()) ?: $country->getName()];
        }
        usort($choices, static fn(array $a, array $b) => strnatcasecmp($a['label'], $b['label']));
        return $choices;
    }

    /** Shipping/payment methods of the rule's folder (where the site's methods live); all folders if none there. */
    private function methods(string $table, int $pid): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeByType(\TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction::class);
        $rows = $qb->select('uid', 'title', 'pid')->from($table)->where($qb->expr()->in('sys_language_uid', [0, -1]))->orderBy('pid')->addOrderBy('sorting')->executeQuery()->fetchAllAssociative();
        $local = array_filter($rows, static fn(array $row) => (int)$row['pid'] === $pid);
        return array_values(array_map(static fn(array $row) => ['value' => (string)$row['uid'], 'label' => $row['title'] . ' [' . $row['uid'] . ']'], $local !== [] ? $local : $rows));
    }

    /** Categories as "Parent › Child" paths. */
    private function categories(): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category');
        $rows = $qb->select('uid', 'title', 'parent')->from('sys_category')->where($qb->expr()->in('sys_language_uid', [0, -1]))->executeQuery()->fetchAllAssociative();
        $byUid = array_column($rows, null, 'uid');
        $path = static function (array $row) use ($byUid): string {
            $parts = [$row['title']];
            for ($i = 0, $p = (int)$row['parent']; $p > 0 && isset($byUid[$p]) && $i < 10; $p = (int)$byUid[$p]['parent'], $i++) {
                array_unshift($parts, $byUid[$p]['title']);
            }
            return implode(' › ', $parts);
        };
        $choices = array_map(static fn(array $row) => ['value' => (string)$row['uid'], 'label' => $path($row)], $rows);
        usort($choices, static fn(array $a, array $b) => strnatcasecmp($a['label'], $b['label']));
        return $choices;
    }

    private function productTypes(): array
    {
        $choices = [];
        foreach ($this->productTypes->all() as $identifier => $type) {
            $choices[] = ['value' => (string)$identifier, 'label' => $this->lang()->sL($type->getLabel())];
        }
        return $choices;
    }

    /** Product attributes: option attributes with their options, numbers, flags, texts. */
    private function attributes(): array
    {
        $pool = $this->connectionPool;
        $qb = $pool->getQueryBuilderForTable('tx_wscommerce_domain_model_attribute');
        $attributes = $qb->select('uid', 'code', 'label', 'frontend_input')->from('tx_wscommerce_domain_model_attribute')
            ->where($qb->expr()->in('sys_language_uid', [0, -1]))->orderBy('label')->executeQuery()->fetchAllAssociative();
        $qb = $pool->getQueryBuilderForTable('tx_wscommerce_domain_model_attributeoption');
        $options = [];
        foreach ($qb->select('uid', 'attribute', 'label')->from('tx_wscommerce_domain_model_attributeoption')
            ->where($qb->expr()->in('sys_language_uid', [0, -1]))->orderBy('sorting')->executeQuery()->fetchAllAssociative() as $option) {
            $options[(int)$option['attribute']][] = ['value' => (string)$option['uid'], 'label' => (string)$option['label']];
        }
        $result = [];
        foreach ($attributes as $attribute) {
            $kind = match ((string)$attribute['frontend_input']) {
                'select', 'multiselect' => 'list',
                'number', 'decimal' => 'number',
                'boolean' => 'boolean',
                default => 'text',
            };
            $entry = ['value' => 'attr:' . $attribute['uid'], 'label' => ($attribute['label'] ?: $attribute['code']) . ' (' . $attribute['code'] . ')', 'kind' => $kind];
            if ($kind === 'list') {
                $entry['choices'] = $options[(int)$attribute['uid']] ?? [];
            }
            $result[] = $entry;
        }
        return $result;
    }

    /** Label key of an operator (XLF ids cannot hold < or >). */
    private static function opKey(string $operator): string
    {
        return ['==' => 'eq', '!=' => 'ne', '>=' => 'ge', '<=' => 'le', '>' => 'gt', '<' => 'lt', '!contains' => 'ncontains', '!in' => 'nin'][$operator] ?? $operator;
    }

    private function lang(): LanguageService
    {
        return $GLOBALS['LANG'];
    }
}

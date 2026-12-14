<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Unit\Magento;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use WapplerSystems\Commerce\Magento\MagentoRuleConverter;

/** The rules of the Magento sample data (fixtures copied verbatim) in the shop's condition trees. */
final class MagentoRuleConverterTest extends UnitTestCase
{
    private function converter(): MagentoRuleConverter
    {
        $categories = ['pants-women' => 11, 'pants-men' => 12, 'tees-women' => 21, 'tees-men' => 22, 'watches' => 31];
        return new MagentoRuleConverter(
            static fn(string $value) => array_values(array_filter(array_map(static fn(string $part) => $categories[preg_replace('/^url_key=/', '', trim($part))] ?? (ctype_digit(trim($part)) ? (int)trim($part) : null), explode(',', $value)))),
            static fn(string $code) => ['sale' => 7][$code] ?? null,
            static fn(int $attribute, string $value) => $value,
        );
    }

    #[Test]
    public function catalogRuleSelectsCategoriesByUrlKey(): void
    {
        $json = '{"type":"Magento\\\\CatalogRule\\\\Model\\\\Rule\\\\Condition\\\\Combine","attribute":null,"operator":null,"value":"1","is_value_processed":null,"aggregator":"all","conditions":[{"type":"Magento\\\\CatalogRule\\\\Model\\\\Rule\\\\Condition\\\\Product","attribute":"category_ids","operator":"()","value":%url_key=pants-women,url_key=pants-men%,"is_value_processed":false}]}';
        self::assertSame(['categories' => [11, 12], 'skus' => []], $this->converter()->catalogSelection($json));
    }

    #[Test]
    public function buyThreeTeesGetTheFourthFree(): void
    {
        $json = '{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Combine","attribute":null,"operator":null,"value":"1","is_value_processed":null,"aggregator":"all","conditions":[{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Product\\\\Found","attribute":null,"operator":null,"value":"1","is_value_processed":null,"aggregator":"all","conditions":[{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Product","attribute":"category_ids","operator":"()","value":%url_key=tees-women,url_key=tees-men%,"is_value_processed":false}]}]}';
        self::assertSame(
            ['type' => 'group', 'aggregator' => 'all', 'value' => true, 'conditions' => [
                ['type' => 'found', 'value' => true, 'aggregator' => 'all', 'conditions' => [
                    ['type' => 'product', 'attribute' => 'category', 'operator' => 'in', 'value' => '21,22'],
                ]],
            ]],
            $this->converter()->cartConditions($json)
        );
        self::assertSame(['buy_x_get_y', '1'], MagentoRuleConverter::action('buy_x_get_y', '1', false));
    }

    #[Test]
    public function subtotalConditionAndFreeShipping(): void
    {
        $json = '{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Combine","attribute":null,"operator":null,"value":"1","is_value_processed":null,"aggregator":"all","conditions":[{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Address","attribute":"base_subtotal","operator":">=","value":"50","is_value_processed":false}]}';
        self::assertSame(
            [['type' => 'cart', 'attribute' => 'subtotal', 'operator' => '>=', 'value' => '50']],
            $this->converter()->cartConditions($json)['conditions']
        );
        self::assertSame(1, MagentoRuleConverter::freeShipping('2'), 'Magento "for shipment with matching items" = whole shipment');
        self::assertSame(2, MagentoRuleConverter::freeShipping('1'), 'Magento "for matching items only"');
        self::assertSame(0, MagentoRuleConverter::freeShipping('0'));
    }

    #[Test]
    public function negatedActionGroupWithCategoryAndAttribute(): void
    {
        // 20 % off $200+, but not on watches that are on sale
        $json = '{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Product\\\\Combine","attribute":null,"operator":null,"value":"1","is_value_processed":null,"aggregator":"all","conditions":[{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Product\\\\Combine","attribute":null,"operator":null,"value":"0","is_value_processed":null,"aggregator":"all","conditions":[{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Product","attribute":"category_ids","operator":"==","value":%url_key=watches%,"is_value_processed":false},{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Product","attribute":"sale","operator":"==","value":"1","is_value_processed":false}]}]}';
        self::assertSame(
            ['type' => 'group', 'aggregator' => 'all', 'value' => true, 'conditions' => [
                ['type' => 'group', 'aggregator' => 'all', 'value' => false, 'conditions' => [
                    ['type' => 'product', 'attribute' => 'category', 'operator' => 'in', 'value' => '31'],
                    ['type' => 'product', 'attribute' => 'attr:7', 'operator' => '==', 'value' => '1'],
                ]],
            ]],
            $this->converter()->cartActions($json)
        );
    }

    #[Test]
    public function emptyAndUnknownParts(): void
    {
        $converter = $this->converter();
        $emptyFound = '{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Combine","value":"1","aggregator":"all","conditions":[{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Product\\\\Found","value":"1","aggregator":"all"}]}';
        self::assertSame([['type' => 'found', 'value' => true, 'aggregator' => 'all', 'conditions' => []]], $converter->cartConditions($emptyFound)['conditions'] ?? null, 'found without conditions: any item');
        self::assertNull($converter->cartActions('{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Product\\\\Combine","value":"1","aggregator":"all"}'), 'no actions: all items');
        $unknown = '{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Combine","value":"1","aggregator":"all","conditions":[{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Address","attribute":"region_id","operator":"==","value":"33"}]}';
        self::assertNull($converter->cartConditions($unknown));
        self::assertSame(['cart condition region_id'], $converter->skipped());
        self::assertSame(['percent', '25.0000'], MagentoRuleConverter::action('to_percent', '75', true));
        self::assertSame(['fixed_item', '5'], MagentoRuleConverter::action('by_fixed', '5', false));
    }
}

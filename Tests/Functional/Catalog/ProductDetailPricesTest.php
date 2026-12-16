<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Catalog;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Catalog\View\VariantView;
use WapplerSystems\Commerce\Pricing\PriceCalculator;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Store\StoreScope;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * The product page loads the prices of all variants at once (store prices, tier prices, rule facts). The variant
 * table must show exactly what pricing each variant on its own shows – with tier prices of a group, a store price –
 * and the loaded tier prices must not outlive the page (a later change is priced at once).
 */
final class ProductDetailPricesTest extends CommerceTestCase
{
    private const TIER = 'tx_wscommerce_domain_model_tierprice';

    /** @return array<string, string|null> sku => display price */
    private function variantPrices(array $groups): array
    {
        $this->frontendRequest();
        return StoreScope::with($this->get(Context::class), self::SITE, 0, function () use ($groups): array {
            $row = $this->get(CatalogRepository::class)->findByUid($this->productUid('DEMO-JACKE'));
            $context = new PriceContext($groups, '1', null, self::SITE);
            $detail = $this->get(ProductViewFactory::class)->detail($row, $context, $this->site()->getDefaultLanguage());
            return array_column(array_map(static fn(VariantView $v) => ['sku' => $v->sku, 'price' => $v->price?->price], $detail->variants), 'price', 'sku');
        });
    }

    /** Each variant priced on its own, without anything loaded in advance. */
    private function single(string $sku, array $groups): string
    {
        $row = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->select(['*'], 'tx_wscommerce_domain_model_product', ['uid' => $this->productUid($sku)])->fetchAssociative();
        return $this->get(PriceCalculator::class)->calculate($row, new PriceContext($groups, '1', null, self::SITE))->unitPrice->toDecimalString(4);
    }

    #[Test]
    public function variantTableEqualsSinglePricing(): void
    {
        $group = (int)$this->getConnectionPool()->getConnectionForTable('fe_groups')->select(['uid'], 'fe_groups', ['pid' => self::$demo['folder']])->fetchOne();
        $connection = $this->getConnectionPool()->getConnectionForTable(self::TIER);
        foreach ([['DEMO-JACKE-ROT-S', '150.00', $group, ''], ['DEMO-JACKE-ROT-M', '10', 0, self::SITE], ['DEMO-JACKE-SCHWARZ-S', '120.00', 0, 'other']] as [$sku, $value, $customerGroup, $site]) {
            $connection->insert(self::TIER, ['pid' => self::$demo['folder'], 'product' => $this->productUid($sku), 'min_qty' => 1, 'value' => $value,
                'value_type' => str_contains($value, '.') ? 'fixed' : 'discount', 'customer_group' => $customerGroup, 'site' => $site]);
        }
        foreach ([[], [$group]] as $groups) {
            $table = $this->variantPrices($groups);
            self::assertCount(6, $table);
            foreach ($table as $sku => $price) {
                self::assertSame(bcadd($this->single($sku, $groups), '0', 2), bcadd((string)$price, '0', 2), $sku . ' ' . json_encode($groups));
            }
        }
        self::assertSame('170.10', bcadd((string)$this->variantPrices([])['DEMO-JACKE-ROT-M'], '0', 2), '10 % for everyone in this store');
        self::assertSame('150.00', bcadd((string)$this->variantPrices([$group])['DEMO-JACKE-ROT-S'], '0', 2), 'group price');
        self::assertSame('189.00', bcadd((string)$this->variantPrices([])['DEMO-JACKE-SCHWARZ-S'], '0', 2), 'other store only');

        // nothing kept after the page: a new tier price counts at once
        $connection->update(self::TIER, ['value' => '100.00'], ['product' => $this->productUid('DEMO-JACKE-ROT-S')]);
        self::assertSame('100.00', bcadd($this->single('DEMO-JACKE-ROT-S', [$group]), '0', 2));
    }
}

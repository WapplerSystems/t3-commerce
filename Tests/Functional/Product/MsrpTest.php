<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Product;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/** The suggested retail price is shown only above the price the customer pays (special prices included). */
final class MsrpTest extends CommerceTestCase
{
    private function msrpShown(string $sku, ?string $msrp, array $fields = []): string
    {
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['msrp' => $msrp] + $fields, ['uid' => $this->productUid($sku)]);
        $this->frontendRequest();
        $row = $this->get(CatalogRepository::class)->findByUid($this->productUid($sku));
        return $this->get(ProductViewFactory::class)->detail($row, new PriceContext(), $this->site()->getDefaultLanguage())->product->msrp;
    }

    #[Test]
    public function shownAboveThePriceOnly(): void
    {
        // the cup costs 14.50
        self::assertSame('19.90', $this->msrpShown('DEMO-TASSE-01', '19.9'));
        self::assertSame('', $this->msrpShown('DEMO-TASSE-01', '14.50'), 'equal to the price: not shown');
        self::assertSame('', $this->msrpShown('DEMO-TASSE-01', '12'), 'below the price: not shown');
        self::assertSame('', $this->msrpShown('DEMO-TASSE-01', null), 'none');
        self::assertSame('14.50', $this->msrpShown('DEMO-TASSE-01', '14.50', ['special_price' => '12.00']), 'above the special price');
    }
}

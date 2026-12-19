<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Catalog;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Catalog\View\VariantView;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Store\StoreScope;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Variant choice of the detail page: each variant carries its own first image (colour variants show their picture)
 * and the option uids of its axis values, through which a colour swatch chooses the variant.
 */
final class VariantChoiceTest extends CommerceTestCase
{
    /** @return array<string, VariantView> sku => variant */
    private function variants(): array
    {
        $this->frontendRequest();
        return StoreScope::with($this->get(Context::class), self::SITE, 0, function (): array {
            $row = $this->get(CatalogRepository::class)->findByUid($this->productUid('DEMO-JACKE'));
            $detail = $this->get(ProductViewFactory::class)->detail($row, new PriceContext([], '1', null, self::SITE), $this->site()->getDefaultLanguage());
            return array_column(array_map(static fn(VariantView $v) => ['sku' => $v->sku, 'v' => $v], $detail->variants), 'v', 'sku');
        });
    }

    private function optionUid(string $attribute, string $label): int
    {
        $qb = $this->getConnectionPool()->getQueryBuilderForTable('tx_wscommerce_domain_model_attributeoption');
        return (int)$qb->select('o.uid')->from('tx_wscommerce_domain_model_attributeoption', 'o')
            ->join('o', 'tx_wscommerce_domain_model_attribute', 'a', 'a.uid = o.attribute')
            ->where($qb->expr()->eq('a.code', $qb->createNamedParameter($attribute)), $qb->expr()->eq('o.label', $qb->createNamedParameter($label)), $qb->expr()->eq('o.sys_language_uid', 0))
            ->executeQuery()->fetchOne();
    }

    #[Test]
    public function variantsCarryTheirImageAndAxisOptions(): void
    {
        $variants = $this->variants();
        self::assertNull($variants['DEMO-JACKE-SCHWARZ-L']->image, 'no image of its own');
        self::assertEqualsCanonicalizing([$this->optionUid('farbe', 'Schwarz'), $this->optionUid('groesse', 'L')], $variants['DEMO-JACKE-SCHWARZ-L']->optionUids);

        // a picture for the red variant in size S
        $storage = $this->get(StorageRepository::class)->getDefaultStorage();
        $path = Environment::getPublicPath() . '/fileadmin/variant-red.png';
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+Qr7YAAAAASUVORK5CYII='));
        $file = $this->get(ResourceFactory::class)->getFileObjectFromCombinedIdentifier($storage->getUid() . ':/variant-red.png');
        $variant = $this->productUid('DEMO-JACKE-ROT-S');
        $this->getConnectionPool()->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'pid' => self::$demo['folder'], 'uid_local' => $file->getUid(), 'uid_foreign' => $variant,
            'tablenames' => 'tx_wscommerce_domain_model_product', 'fieldname' => 'images', 'sorting_foreign' => 1,
        ]);
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')->update('tx_wscommerce_domain_model_product', ['images' => 1], ['uid' => $variant]);

        $variants = $this->variants();
        self::assertSame('variant-red.png', $variants['DEMO-JACKE-ROT-S']->image?->getName());
        self::assertSame(['variant-red.png'], array_map(static fn($f) => $f->getName(), $variants['DEMO-JACKE-ROT-S']->images), 'its gallery');
        self::assertNull($variants['DEMO-JACKE-ROT-M']->image, 'only the variant with the picture');
    }

    #[Test]
    public function axesListTheirOptionsInTheOrderOfTheOptionList(): void
    {
        $this->frontendRequest();
        $axes = StoreScope::with($this->get(Context::class), self::SITE, 0, function (): array {
            $row = $this->get(CatalogRepository::class)->findByUid($this->productUid('DEMO-JACKE'));
            return $this->get(ProductViewFactory::class)->detail($row, new PriceContext([], '1', null, self::SITE), $this->site()->getDefaultLanguage())->axes;
        });
        $labels = array_map(static fn(array $axis) => [$axis['label'], array_map(static fn($o) => $o->label, $axis['options']), $axis['swatches']], $axes);
        self::assertSame([['Farbe', ['Rot', 'Schwarz'], true], ['Größe', ['S', 'M', 'L'], false]], $labels, 'colours as swatches, sizes as text, in option order');
    }
}

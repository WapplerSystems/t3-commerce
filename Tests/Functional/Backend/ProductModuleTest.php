<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Backend;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Module\ModuleRegistry;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use WapplerSystems\Commerce\Controller\Backend\ProductModuleController;
use WapplerSystems\Commerce\Pricing\PriceIndex\PriceIndexer;
use WapplerSystems\Commerce\Pricing\PriceIndex\PriceIndexRepository;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Product module: list with search (also variant SKUs) and filters, quick edit through the DataHandler (only changed
 * values, invalid ones rejected, records of other folders ignored), mass actions, variant matrix.
 */
final class ProductModuleTest extends CommerceTestCase
{
    private const TABLE = 'tx_wscommerce_domain_model_product';

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser('de');
    }

    private function call(array $params, string $method = 'GET'): ResponseInterface
    {
        $request = (new ServerRequest('https://shop.example.com/typo3/module/commerce/products', $method))
            ->withQueryParams($method === 'GET' ? $params : ['id' => $params['id']])
            ->withParsedBody($method === 'POST' ? $params : null)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('module', $this->get(ModuleRegistry::class)->getModule('commerce_products'))
            ->withAttribute('route', $this->get(Router::class)->getRoute('commerce_products'))
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams(['HTTPS' => 'on', 'HTTP_HOST' => 'shop.example.com', 'SCRIPT_NAME' => '/typo3/index.php']));
        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $this->get(ProductModuleController::class)->handleRequest($request);
    }

    private function html(array $params): string
    {
        return (string)$this->call(['id' => self::$demo['folder']] + $params)->getBody();
    }

    /** Also of hidden products (row() and Connection::select() apply the default restrictions). */
    private function field(string $sku, string $field): mixed
    {
        $qb = $this->getConnectionPool()->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll();
        return $qb->select($field)->from(self::TABLE)
            ->where($qb->expr()->eq('sku', $qb->createNamedParameter($sku)), $qb->expr()->eq('deleted', 0), $qb->expr()->eq('sys_language_uid', 0))
            ->executeQuery()->fetchOne();
    }

    #[Test]
    public function listSearchesAndFilters(): void
    {
        $html = $this->html([]);
        self::assertStringContainsString('DEMO-TASSE-01', $html);
        self::assertStringContainsString('DEMO-JACKE', $html);
        self::assertStringNotContainsString('DEMO-JACKE-ROT-S', $html, 'variants are not listed, they belong to their parent');
        self::assertStringContainsString('6 Varianten', $html);

        $html = $this->html(['search' => 'JACKE-SCHWARZ-L']);
        self::assertStringContainsString('DEMO-JACKE', $html, 'found by a variant SKU');
        self::assertStringNotContainsString('DEMO-TASSE-01', $html);

        $html = $this->html(['type' => 'configurable']);
        self::assertStringContainsString('DEMO-JACKE', $html);
        self::assertStringNotContainsString('DEMO-TASSE-01', $html);

        $this->getConnectionPool()->getConnectionForTable(self::TABLE)->update(self::TABLE, ['stock' => 0, 'backorders' => 0], ['uid' => $this->productUid('DEMO-TASSE-01')]);
        $html = $this->html(['stock' => 'out']);
        self::assertStringContainsString('DEMO-TASSE-01', $html);
        self::assertStringNotContainsString('DEMO-JACKE', $html, 'some variants are available');
    }

    #[Test]
    public function quickEditSavesOnlyChangedAndValidValues(): void
    {
        $cup = $this->productUid('DEMO-TASSE-01');
        $before = (int)$this->field('DEMO-TASSE-01', 'tstamp');
        $this->call(['id' => self::$demo['folder'], 'action' => 'save', 'data' => [
            $cup => ['price' => '12,90', 'special_price' => '', 'stock' => '17'],
            $this->productUid('DEMO-MUEHLE-01') => ['price' => 'zwölf'],
            1 => ['price' => '1.00'],
        ]], 'POST');
        self::assertSame(['12.9000', 17], [(string)$this->field('DEMO-TASSE-01', 'price'), (int)$this->field('DEMO-TASSE-01', 'stock')]);
        self::assertNotSame('zwölf', (string)$this->field('DEMO-MUEHLE-01', 'price'));
        self::assertGreaterThanOrEqual($before, (int)$this->field('DEMO-TASSE-01', 'tstamp'));
        self::assertNotFalse($this->row('sys_history', ['tablename' => self::TABLE, 'recuid' => $cup]), 'through the DataHandler (history)');
        self::assertSame('12.9000', bcadd((string)$this->row(PriceIndexRepository::TABLE, ['product' => $cup, 'site' => self::SITE, 'customer_group' => 0])['price'], '0', 4), 'price index follows');
    }

    #[Test]
    public function massActionsHideShowAndChangeVisibility(): void
    {
        $this->get(PriceIndexer::class)->rebuild();
        $uids = [$this->productUid('DEMO-TASSE-01'), $this->productUid('DEMO-JACKE')];
        self::assertNotFalse($this->row(PriceIndexRepository::TABLE, ['product' => $uids[0]]));
        $this->call(['id' => self::$demo['folder'], 'action' => 'mass', 'operation' => 'hide', 'selected' => $uids], 'POST');
        self::assertSame([1, 1], [(int)$this->field('DEMO-TASSE-01', 'hidden'), (int)$this->field('DEMO-JACKE', 'hidden')]);
        self::assertFalse($this->row(PriceIndexRepository::TABLE, ['product' => $uids[0]]), 'hidden products leave the price index');

        $this->call(['id' => self::$demo['folder'], 'action' => 'mass', 'operation' => 'show', 'selected' => $uids], 'POST');
        $this->call(['id' => self::$demo['folder'], 'action' => 'mass', 'operation' => 'visibility-3', 'selected' => [$uids[0]]], 'POST');
        self::assertSame([0, 3], [(int)$this->field('DEMO-TASSE-01', 'hidden'), (int)$this->field('DEMO-TASSE-01', 'visibility')]);
        self::assertNotFalse($this->row(PriceIndexRepository::TABLE, ['product' => $uids[0]]));
    }

    #[Test]
    public function deletingAConfigurableProductDeletesItsVariants(): void
    {
        $variant = $this->productUid('DEMO-JACKE-ROT-S');
        $this->call(['id' => self::$demo['folder'], 'action' => 'mass', 'operation' => 'delete', 'selected' => [$this->productUid('DEMO-JACKE')]], 'POST');
        self::assertFalse($this->field('DEMO-JACKE', 'uid'), 'deleted');
        self::assertFalse($this->field('DEMO-JACKE-ROT-S', 'uid'), 'its variants too, no orphans');
        self::assertSame(1, (int)$this->getConnectionPool()->getConnectionForTable(self::TABLE)->fetchOne('SELECT deleted FROM ' . self::TABLE . ' WHERE uid = ?', [$variant]), 'soft delete: can be restored');
    }

    #[Test]
    public function formShowsWhatTheTypeNeedsAndVariantsInOptionOrder(): void
    {
        $types = $GLOBALS['TCA'][self::TABLE]['types'];
        self::assertStringContainsString('product.tab.variants', $types['configurable']['showitem']);
        self::assertStringNotContainsString('product.tab.prices', $types['configurable']['showitem'], 'prices live on the variants');
        self::assertStringContainsString('product.tab.inventory', $types['simple']['showitem']);
        self::assertStringNotContainsString('product.tab.inventory', $types['downloadable']['showitem']);
        foreach ($types as $type => $definition) {
            self::assertLessThanOrEqual(9, substr_count($definition['showitem'], '--div--'), $type . ': few tabs');
        }

        $jacket = $this->getConnectionPool()->getConnectionForTable(self::TABLE)->select(['uid', 'attribute_set'], self::TABLE, ['uid' => $this->productUid('DEMO-JACKE')])->fetchAssociative();
        $matrix = $this->get(\WapplerSystems\Commerce\Product\VariantMatrix::class)->build($jacket);
        self::assertSame(['Farbe', 'Größe'], $matrix['axes']);
        self::assertSame(
            ['DEMO-JACKE-ROT-S', 'DEMO-JACKE-ROT-M', 'DEMO-JACKE-ROT-L', 'DEMO-JACKE-SCHWARZ-S', 'DEMO-JACKE-SCHWARZ-M', 'DEMO-JACKE-SCHWARZ-L'],
            array_column($matrix['variants'], 'sku'),
            'in the order of the option lists',
        );
        self::assertSame(['Rot', 'Schwarz'], array_column($matrix['grid']['rows'], 'label'));
        self::assertSame(['S', 'M', 'L'], $matrix['grid']['columns']);
    }

    #[Test]
    public function variantMatrixShowsAxesAndSavesCells(): void
    {
        $html = $this->html(['action' => 'variants', 'product' => $this->productUid('DEMO-JACKE')]);
        foreach (['DEMO-JACKE-ROT-S', 'DEMO-JACKE-SCHWARZ-L', '>Rot<', '>Schwarz<', '>S<', '>M<', '>L<', 'value="159.00"'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        $variant = $this->productUid('DEMO-JACKE-ROT-L');
        self::assertStringContainsString('name="data[' . $variant . '][stock]"', $html);

        $this->call(['id' => self::$demo['folder'], 'action' => 'save', 'data' => [$variant => ['stock' => '5', 'price' => '179.00', 'special_price' => '']]], 'POST');
        self::assertSame([5, '179.0000'], [(int)$this->field('DEMO-JACKE-ROT-L', 'stock'), (string)$this->field('DEMO-JACKE-ROT-L', 'price')]);

        $response = $this->call(['id' => self::$demo['folder'], 'action' => 'variants', 'product' => $this->productUid('DEMO-TASSE-01')]);
        self::assertSame(302, $response->getStatusCode(), 'not configurable: back to the list');
    }
}

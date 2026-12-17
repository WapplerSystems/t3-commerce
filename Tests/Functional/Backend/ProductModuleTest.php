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
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Product module: list with search (also variant SKUs) and filters, variant matrix. Read only: values are edited in the
 * product form, there is no quick edit and no mass action.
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
    public function listAndMatrixAreReadOnly(): void
    {
        $cup = $this->productUid('DEMO-TASSE-01');
        $price = (string)$this->field('DEMO-TASSE-01', 'price');
        foreach ([$this->html([]), $this->html(['action' => 'variants', 'product' => $this->productUid('DEMO-JACKE')])] as $html) {
            self::assertStringNotContainsString('name="data[', $html, 'no quick edit');
            self::assertStringNotContainsString('name="selected[]"', $html, 'no mass action');
        }
        foreach (['save' => ['data' => [$cup => ['price' => '1.00']]], 'mass' => ['operation' => 'hide', 'selected' => [$cup]]] as $action => $params) {
            $this->call(['id' => self::$demo['folder'], 'action' => $action] + $params, 'POST');
        }
        self::assertSame([$price, 0], [(string)$this->field('DEMO-TASSE-01', 'price'), (int)$this->field('DEMO-TASSE-01', 'hidden')], 'old actions change nothing');
    }

    #[Test]
    public function deletingAConfigurableProductDeletesItsVariants(): void
    {
        $variant = $this->productUid('DEMO-JACKE-ROT-S');
        $dataHandler = \TYPO3\CMS\Core\Utility\GeneralUtility::makeInstance(\TYPO3\CMS\Core\DataHandling\DataHandler::class);
        $dataHandler->start([], [self::TABLE => [$this->productUid('DEMO-JACKE') => ['delete' => 1]]]);
        $dataHandler->process_cmdmap();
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
    public function variantMatrixShowsAxesAndLinksTheVariants(): void
    {
        $html = $this->html(['action' => 'variants', 'product' => $this->productUid('DEMO-JACKE')]);
        foreach (['DEMO-JACKE-ROT-S', 'DEMO-JACKE-SCHWARZ-L', '>Rot<', '>Schwarz<', '>S<', '>M<', '>L<', '159.00'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringContainsString('edit%5B' . self::TABLE . '%5D%5B' . $this->productUid('DEMO-JACKE-ROT-L') . '%5D=edit', $html, 'each variant opens in the product form');

        $response = $this->call(['id' => self::$demo['folder'], 'action' => 'variants', 'product' => $this->productUid('DEMO-TASSE-01')]);
        self::assertSame(302, $response->getStatusCode(), 'not configurable: back to the list');
    }
}

<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Pricing;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use WapplerSystems\Commerce\Catalog\CatalogQuery;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Catalog\View\ProductCard;
use WapplerSystems\Commerce\Command\PriceIndexCommand;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\PriceIndex\PriceIndexer;
use WapplerSystems\Commerce\Pricing\PriceIndex\PriceIndexRepository;
use WapplerSystems\Commerce\Search\SearchIndexQueue;
use WapplerSystems\Commerce\Store\StoreScope;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * The price index must show exactly what the live calculation shows – for every product, store and customer group –
 * and follow changes: product saves at once, timed changes through wscommerce:price:index, global changes by emptying
 * (listings fall back to the live calculation, never to an old price).
 */
final class PriceIndexTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $this->get(PriceIndexer::class)->rebuild();
    }

    /** @return array<int, ProductCard> */
    private function cards(bool $live, array $groups = []): array
    {
        $this->frontendRequest();
        return StoreScope::with($this->get(Context::class), self::SITE, 0, function () use ($live, $groups) {
            $rows = $this->get(CatalogRepository::class)->find(new CatalogQuery([self::$demo['folder']]), 1000);
            $cards = $this->get(ProductViewFactory::class)->cards($rows, new PriceContext($groups, '1', $this->get(Context::class)->getPropertyFromAspect('date', 'full'), self::SITE), $live);
            return array_column(array_map(static fn(ProductCard $c) => ['uid' => $c->uid, 'card' => $c], $cards), 'card', 'uid');
        });
    }

    private static function summary(ProductCard $card): array
    {
        return [
            $card->price?->price, $card->price?->regularPrice, $card->price?->isFrom, $card->inStock, $card->backorder,
            $card->variantCount, array_map(static fn($o) => $o->uid, $card->swatches), $card->msrp,
        ];
    }

    private function indexRow(string $sku, int $group = 0): array|false
    {
        return $this->row(PriceIndexRepository::TABLE, ['product' => $this->productUid($sku), 'site' => self::SITE, 'customer_group' => $group]);
    }

    private function setNow(int $timestamp): void
    {
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new \DateTimeImmutable('@' . $timestamp)));
    }

    #[Test]
    public function indexEqualsTheLiveCalculationForEveryProductAndGroup(): void
    {
        $groups = array_map('intval', $this->getConnectionPool()->getConnectionForTable('fe_groups')->select(['uid'], 'fe_groups', ['pid' => self::$demo['folder']])->fetchFirstColumn());
        foreach ([[], ...array_map(static fn(int $g) => [$g], $groups)] as $customerGroups) {
            $live = $this->cards(true, $customerGroups);
            $indexed = $this->cards(false, $customerGroups);
            self::assertNotEmpty($live);
            self::assertSame(array_keys($live), array_keys($indexed));
            foreach ($live as $uid => $card) {
                self::assertSame(self::summary($card), self::summary($indexed[$uid]), sprintf('product %d, groups %s', $uid, json_encode($customerGroups)));
            }
        }
        self::assertNotFalse($this->indexRow('DEMO-JACKE'), 'configurable products are indexed');
        self::assertFalse($this->indexRow('DEMO-JACKE-ROT-S'), 'variants are not (they belong to their parent)');
    }

    #[Test]
    public function productChangeIsIndexedAtOnce(): void
    {
        $dataHandler = $this->get(DataHandler::class);
        $dataHandler->start(['tx_wscommerce_domain_model_product' => [$this->productUid('DEMO-TASSE-01') => ['special_price' => '9.99']]], []);
        $dataHandler->process_datamap();
        self::assertSame('9.9900', bcadd((string)$this->indexRow('DEMO-TASSE-01')['price'], '0', 4));
        self::assertSame('9.99', $this->cards(false)[$this->productUid('DEMO-TASSE-01')]->price->price);

        // a variant's price changes its parent's "from" price
        $dataHandler = $this->get(DataHandler::class);
        $dataHandler->start(['tx_wscommerce_domain_model_product' => [$this->productUid('DEMO-JACKE-ROT-S') => ['special_price' => '1.00']]], []);
        $dataHandler->process_datamap();
        self::assertSame('1.0000', bcadd((string)$this->indexRow('DEMO-JACKE')['price'], '0', 4));
    }

    #[Test]
    public function timedSpecialPriceBecomesDueAndIsRecomputed(): void
    {
        $now = time();
        $cup = $this->productUid('DEMO-TASSE-01');
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['special_price' => '5.00', 'special_from' => $now + 3600], ['uid' => $cup]);
        $this->get(PriceIndexer::class)->reindex([$cup]);
        $row = $this->indexRow('DEMO-TASSE-01');
        self::assertSame([$now + 3600, '14.5000'], [(int)$row['valid_until'], bcadd((string)$row['price'], '0', 4)], 'not yet, valid until the start');

        // an hour later: the row is not used any more (live price), the command recomputes it
        $this->setNow($now + 3601);
        self::assertSame('5.00', $this->cards(false)[$cup]->price->price, 'an outdated row is never shown');
        self::assertSame([$cup], $this->get(PriceIndexer::class)->due());
        $tester = new CommandTester($this->get(PriceIndexCommand::class));
        $tester->execute([]);
        self::assertStringContainsString('1 products changed by time', $tester->getDisplay());
        $row = $this->indexRow('DEMO-TASSE-01');
        self::assertSame(['5.0000', 0], [bcadd((string)$row['price'], '0', 4), (int)$row['valid_until']]);
    }

    #[Test]
    public function globalChangeEmptiesTheIndexAndTheCommandRefillsIt(): void
    {
        $this->get(SearchIndexQueue::class)->everything();
        self::assertSame(0, $this->getConnectionPool()->getConnectionForTable(PriceIndexRepository::TABLE)->count('*', PriceIndexRepository::TABLE, []));
        self::assertSame('14.50', $this->cards(false)[$this->productUid('DEMO-TASSE-01')]->price->price, 'listings compute live meanwhile');
        $tester = new CommandTester($this->get(PriceIndexCommand::class));
        $tester->execute(['--limit' => '1000']);
        self::assertNotFalse($this->indexRow('DEMO-TASSE-01'));
    }

    #[Test]
    public function soldOutByAnOrderIsIndexed(): void
    {
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['stock' => 1, 'backorders' => 0], ['uid' => $this->productUid('DEMO-MUEHLE-01')]);
        $this->get(PriceIndexer::class)->reindex([$this->productUid('DEMO-MUEHLE-01')]);
        self::assertSame(1, (int)$this->indexRow('DEMO-MUEHLE-01')['in_stock']);
        $this->placeOrder(['DEMO-MUEHLE-01' => 1]);
        self::assertSame(0, (int)$this->indexRow('DEMO-MUEHLE-01')['in_stock'], 'the last piece is sold');
    }
}

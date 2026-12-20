<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Frontend;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Tester\CommandTester;
use WapplerSystems\Commerce\Command\WarmupCommand;
use WapplerSystems\Commerce\Product\Visibility;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;
use WapplerSystems\Commerce\Warmup\WarmupFetcher;
use WapplerSystems\Commerce\Warmup\WarmupUrlCollector;

/**
 * Cache warmup: which URLs a visitor without login can open (pages, product pages, per language), and how the
 * fetch reports what went wrong.
 */
final class WarmupTest extends CommerceTestCase
{
    private const PRODUCTS = 'tx_wscommerce_domain_model_product';

    protected function siteLanguages(): array
    {
        return [...parent::siteLanguages(), ['title' => 'English', 'enabled' => true, 'languageId' => 1, 'base' => '/en/', 'locale' => 'en_US.UTF-8', 'flag' => 'gb']];
    }

    #[Test]
    public function collectsWhatAVisitorWithoutLoginCanOpen(): void
    {
        $pages = $this->getConnectionPool()->getConnectionForTable('pages');
        $insert = function (array $row) use ($pages): int {
            $pages->insert('pages', $row + ['hidden' => 0, 'doktype' => 1, 'perms_everybody' => 31]);
            return (int)$pages->lastInsertId();
        };
        $hidden = $insert(['pid' => 1, 'title' => 'Versteckt', 'slug' => '/versteckt', 'hidden' => 1]);
        $belowHidden = $insert(['pid' => $hidden, 'title' => 'Darunter', 'slug' => '/versteckt/darunter']);
        $members = $insert(['pid' => 1, 'title' => 'Nur Mitglieder', 'slug' => '/mitglieder', 'fe_group' => '1']);
        $shortcut = $insert(['pid' => 1, 'title' => 'Kurzlink', 'slug' => '/kurzlink', 'doktype' => 4]);
        $behindShortcut = $insert(['pid' => $shortcut, 'title' => 'Dahinter', 'slug' => '/kurzlink/dahinter']);
        $part = $this->firstProducts(2)[1];
        $this->getConnectionPool()->getConnectionForTable(self::PRODUCTS)->update(self::PRODUCTS, ['visibility' => Visibility::NOT_INDIVIDUALLY], ['uid' => $part]);

        $urls = $this->get(WarmupUrlCollector::class)->collect($this->site(), 0);
        $pageUids = array_column(array_filter($urls, static fn(array $entry) => $entry['type'] === 'page'), 'uid');
        $productUids = array_column(array_filter($urls, static fn(array $entry) => $entry['type'] === 'product'), 'uid');

        self::assertSame(1, $pageUids[0], 'the tree starts at the root page');
        self::assertContains($behindShortcut, $pageUids, 'pages below a shortcut are walked');
        foreach ([$shortcut, $hidden, $belowHidden, $members, self::$demo['detail'], self::$demo['cart'], self::$demo['checkout'], self::$demo['account']] as $left) {
            self::assertNotContains($left, $pageUids, 'page ' . $left);
        }
        self::assertNotContains($part, $productUids, 'not visible individually: no page of its own');
        self::assertContains($this->firstProducts(1)[0], $productUids);
        self::assertCount($this->productsWithPage(), $productUids, 'one URL per product with a page, no variants');
        self::assertSame(array_values(array_unique($pageUids)), array_values($pageUids));
        $entry = array_values(array_filter($urls, static fn(array $entry) => $entry['uid'] === $behindShortcut && $entry['type'] === 'page'))[0];
        self::assertSame('https://shop.example.com/kurzlink/dahinter', $entry['url']);
        self::assertSame($this->productUrl($productUids[0]), $urls[count($pageUids)]['url']);
    }

    #[Test]
    public function aTranslationGetsOnlyWhatIsTranslated(): void
    {
        $category = (int)$this->getConnectionPool()->getConnectionForTable('pages')
            ->select(['uid'], 'pages', ['title' => 'Kaffee', 'sys_language_uid' => 0])->fetchOne() ?: $this->categoryPage();
        $pages = $this->getConnectionPool()->getConnectionForTable('pages');
        foreach ([[1, '/'], [$category, '/coffee']] as [$parent, $slug]) {
            $pid = (int)$pages->select(['pid'], 'pages', ['uid' => $parent])->fetchOne();
            $pages->insert('pages', ['pid' => $pid, 'title' => 'EN ' . $parent, 'slug' => $slug, 'sys_language_uid' => 1, 'l10n_parent' => $parent, 'doktype' => 1, 'perms_everybody' => 31]);
        }
        $product = $this->firstProducts(1)[0];
        $products = $this->getConnectionPool()->getConnectionForTable(self::PRODUCTS);
        $row = $products->select(['*'], self::PRODUCTS, ['uid' => $product])->fetchAssociative();
        unset($row['uid']);
        $products->insert(self::PRODUCTS, ['sys_language_uid' => 1, 'l10n_parent' => $product, 'l10n_source' => $product, 'slug' => $row['slug'] . '-en', 'title' => 'EN product'] + $row);

        $urls = $this->get(WarmupUrlCollector::class)->collect($this->site(), 1);

        $english = $this->site()->getLanguageById(1);
        self::assertSame([
            ['url' => $this->pageUrl(1, 1), 'language' => 1, 'type' => 'page', 'uid' => 1],
            ['url' => 'https://shop.example.com/en/coffee', 'language' => 1, 'type' => 'page', 'uid' => $category],
            ['url' => $this->productUrl($product, 1), 'language' => 1, 'type' => 'product', 'uid' => $product],
        ], $urls);
        self::assertStringStartsWith('https://shop.example.com/en/', $urls[2]['url'], (string)$english->getBase());
    }

    #[Test]
    public function theFetchReportsEveryAnswerAndFailure(): void
    {
        $mock = new MockHandler([
            new Response(200),
            new Response(404),
            new ConnectException('connection refused', new Request('GET', 'https://shop.example.com/c')),
        ]);
        $seen = [];
        $this->get(WarmupFetcher::class)->fetch(
            ['https://shop.example.com/a', 'https://shop.example.com/b', 'https://shop.example.com/c'],
            1,
            static function (string $url, int $status, float $seconds, string $error) use (&$seen): void {
                $seen[$url] = [$status, $error];
            },
            new Client(['handler' => HandlerStack::create($mock)]),
        );

        self::assertSame([200, ''], $seen['https://shop.example.com/a']);
        self::assertSame([404, ''], $seen['https://shop.example.com/b']);
        self::assertSame(0, $seen['https://shop.example.com/c'][0]);
        self::assertStringContainsString('connection refused', $seen['https://shop.example.com/c'][1]);
        self::assertSame(WarmupFetcher::USER_AGENT, $mock->getLastRequest()?->getHeaderLine('User-Agent'));
    }

    #[Test]
    public function dryRunListsTheUrls(): void
    {
        $tester = new CommandTester($this->get(WarmupCommand::class));

        self::assertSame(0, $tester->execute(['--site' => 'main', '--dry-run' => true, '--no-products' => true, '--language' => '0']));
        $lines = array_filter(explode("\n", trim($tester->getDisplay())));
        self::assertContains($this->pageUrl(1), $lines);
        self::assertSame([], array_filter($lines, static fn(string $line) => str_contains($line, 'tx_wscommerce') || !str_starts_with($line, 'https://shop.example.com/')));
    }

    private function pageUrl(int $page, int $language = 0): string
    {
        return (string)$this->site()->getRouter()->generateUri($page, ['_language' => $this->site()->getLanguageById($language)]);
    }

    private function productUrl(int $product, int $language = 0): string
    {
        return (string)$this->site()->getRouter()->generateUri(self::$demo['detail'], [
            '_language' => $this->site()->getLanguageById($language),
            'tx_wscommerce_productdetail' => ['action' => 'show', 'controller' => 'Product', 'product' => $product],
        ]);
    }

    /** @return list<int> uids of the first visible products with a page of their own */
    private function firstProducts(int $count): array
    {
        $qb = $this->getConnectionPool()->getQueryBuilderForTable(self::PRODUCTS);
        return array_map('intval', $qb->select('uid')->from(self::PRODUCTS)
            ->where(
                $qb->expr()->eq('sys_language_uid', 0),
                $qb->expr()->eq('parent', 0),
                $qb->expr()->neq('visibility', Visibility::NOT_INDIVIDUALLY),
            )
            ->orderBy('sorting')->setMaxResults($count)
            ->executeQuery()->fetchFirstColumn());
    }

    private function productsWithPage(): int
    {
        $qb = $this->getConnectionPool()->getQueryBuilderForTable(self::PRODUCTS);
        return (int)$qb->count('uid')->from(self::PRODUCTS)
            ->where(
                $qb->expr()->in('sys_language_uid', [0, -1]),
                $qb->expr()->eq('parent', 0),
                $qb->expr()->neq('visibility', Visibility::NOT_INDIVIDUALLY),
            )
            ->executeQuery()->fetchOne();
    }

    /** a category page of the demo: a sibling of the cart page that is none of the special pages */
    private function categoryPage(): int
    {
        $shop = (int)$this->getConnectionPool()->getConnectionForTable('pages')->select(['pid'], 'pages', ['uid' => self::$demo['cart']])->fetchOne();
        $qb = $this->getConnectionPool()->getQueryBuilderForTable('pages');
        return (int)$qb->select('uid')->from('pages')
            ->where(
                $qb->expr()->eq('pid', $shop),
                $qb->expr()->eq('sys_language_uid', 0),
                $qb->expr()->notIn('uid', [self::$demo['detail'], self::$demo['cart'], self::$demo['checkout'], self::$demo['account']]),
            )
            ->orderBy('sorting')->setMaxResults(1)
            ->executeQuery()->fetchOne();
    }
}

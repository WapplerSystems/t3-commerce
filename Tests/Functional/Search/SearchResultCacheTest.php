<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Search;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;
use WapplerSystems\Commerce\Search\SearchResultCache;

/**
 * Rendered search results: the HTML comes back with the assets its templates registered, and every flush that
 * empties the cached listings (group "pages" by product / price rule tag) or the indexer empties it too.
 */
final class SearchResultCacheTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['wapplersystems/form', 'wapplersystems/commerce'];

    /** like an installation that moves the cache to another backend in settings.php: the group has to stay */
    protected array $configurationToUseInTestInstance = [
        'SYS' => ['caching' => ['cacheConfigurations' => ['ws_commerce_search' => [
            'backend' => \TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend::class,
        ]]]],
    ];

    private function store(string $identifier): void
    {
        $cache = $this->get(SearchResultCache::class);
        $assets = $this->get(AssetCollector::class);
        $assets->addJavaScript('page-script', 'EXT:ws_commerce/Resources/Public/JavaScript/cart-sync.js');
        $before = $cache->assetSnapshot();
        // what the search template registers while rendering
        $assets->addJavaScript('ws-commerce-search', 'EXT:ws_commerce/Resources/Public/JavaScript/search.js', ['type' => 'module']);
        $assets->addInlineStyleSheet('search-inline', '.wsc-search{}');
        $assets->addJavaScriptModule('@wapplersystems/commerce/search.js');
        $cache->set($identifier, '<div class="wsc-search">results</div>', $before);
    }

    #[Test]
    public function htmlAndTheAssetsRegisteredWhileRenderingComeBack(): void
    {
        $identifier = SearchResultCache::identifier(['main', 0, 'jacket']);
        $this->store($identifier);
        // next request: an empty asset collector
        $assets = new AssetCollector();
        $cache = new SearchResultCache($this->get(CacheManager::class), $assets);

        self::assertSame('<div class="wsc-search">results</div>', $cache->get($identifier));
        self::assertSame(['ws-commerce-search'], array_keys($assets->getJavaScripts()), 'only what the rendering added');
        self::assertSame(['type' => 'module'], $assets->getJavaScripts()['ws-commerce-search']['attributes']);
        self::assertSame('.wsc-search{}', $assets->getInlineStyleSheets()['search-inline']['source']);
        self::assertSame(['@wapplersystems/commerce/search.js'], $assets->getJavaScriptModules());
        self::assertNull($cache->get(SearchResultCache::identifier(['main', 0, 'shirt'])));
    }

    #[Test]
    public function flushedWithTheProductAndPriceRuleTagsOfThePageCache(): void
    {
        foreach ([ProductRowRepository::TABLE, PriceRuleRepository::TABLE] as $tag) {
            $identifier = SearchResultCache::identifier([$tag]);
            $this->store($identifier);
            self::assertNotNull($this->get(SearchResultCache::class)->get($identifier));
            $this->get(CacheManager::class)->flushCachesInGroupByTags('pages', [$tag]);
            self::assertNull($this->get(SearchResultCache::class)->get($identifier), $tag);
        }
    }

    #[Test]
    public function flushedByTheIndexer(): void
    {
        $identifier = SearchResultCache::identifier(['main', 0, 'jacket']);
        $this->store($identifier);
        $this->get(SearchResultCache::class)->flush();
        self::assertNull($this->get(SearchResultCache::class)->get($identifier));
    }

    #[Test]
    public function anUnusableCacheOnlyCostsSpeed(): void
    {
        // e.g. the table is missing because the database compare has not run after the update
        $this->getConnectionPool()->getConnectionForTable('cache_ws_commerce_search')->executeStatement('DROP TABLE cache_ws_commerce_search');
        $identifier = SearchResultCache::identifier(['main', 0, 'jacket']);
        $this->store($identifier);
        self::assertNull($this->get(SearchResultCache::class)->get($identifier));
        $this->get(SearchResultCache::class)->flush();
    }
}

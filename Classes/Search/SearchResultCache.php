<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Exception\NoSuchCacheException;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Page\AssetCollector;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;

/**
 * Rendered result pages of the product search (cache "ws_commerce_search", group "pages").
 *
 * The search plugin is not cached by the page cache (its arguments are no cHash parameters), so without this every
 * search asked Meilisearch, loaded the products and rendered the cards again. An entry is the HTML of the plugin plus
 * the assets its templates registered (f:asset.script/css), which a cache hit adds again.
 *
 * Invalidation: the entries carry the same tags as the cached listings (product table, price rules) – the
 * DataHandler, the price index, orders, refunds and the API flush these in group "pages". The indexer empties the
 * cache once more after writing to Meilisearch, so no result of a not yet updated index stays behind.
 *
 * A cache that cannot be used (table missing before the database compare, Redis down) only costs speed: the search
 * runs uncached and the problem is logged.
 */
final class SearchResultCache
{
    public const CACHE = 'ws_commerce_search';
    private const TAG = 'ws_commerce_search';
    /** safety net next to the tags (time-dependent visibility without a price index run) */
    private const LIFETIME = 3600;
    private const ASSET_TYPES = ['JavaScripts', 'StyleSheets', 'InlineJavaScripts', 'InlineStyleSheets'];

    public function __construct(
        private readonly CacheManager $cacheManager,
        private readonly AssetCollector $assets,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /** @param array<mixed> $parts everything the output depends on */
    public static function identifier(array $parts): string
    {
        return hash('xxh128', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    /** HTML of a cached result page (its assets are registered again), null when there is none. */
    public function get(string $identifier): ?string
    {
        try {
            $entry = $this->cache()?->get($identifier);
        } catch (\Throwable $e) {
            $this->failed($e);
            return null;
        }
        if (!is_array($entry) || !is_string($entry['html'] ?? null)) {
            return null;
        }
        foreach ($entry['assets'] ?? [] as $type => $assets) {
            if ($type === 'JavaScriptModules') {
                array_map($this->assets->addJavaScriptModule(...), array_map(strval(...), (array)$assets));
                continue;
            }
            if (!in_array($type, self::ASSET_TYPES, true)) {
                continue;
            }
            $add = 'add' . substr($type, 0, -1);
            foreach ($assets as $name => $asset) {
                $this->assets->{$add}((string)$name, (string)($asset['source'] ?? ''), (array)($asset['attributes'] ?? []), (array)($asset['options'] ?? []));
            }
        }
        return $entry['html'];
    }

    /** @return array<string, array<array-key, mixed>> assets registered so far, per type */
    public function assetSnapshot(): array
    {
        $snapshot = [];
        foreach (self::ASSET_TYPES as $type) {
            $snapshot[$type] = $this->assets->{'get' . $type}();
        }
        $snapshot['JavaScriptModules'] = array_fill_keys($this->assets->getJavaScriptModules(), true);
        return $snapshot;
    }

    /** @param array<string, array<array-key, mixed>> $before assetSnapshot() taken before rendering */
    public function set(string $identifier, string $html, array $before): void
    {
        $added = [];
        foreach ($this->assetSnapshot() as $type => $assets) {
            $new = array_diff_key($assets, $before[$type] ?? []);
            if ($new !== []) {
                $added[$type] = $type === 'JavaScriptModules' ? array_keys($new) : $new;
            }
        }
        try {
            $this->cache()?->set($identifier, ['html' => $html, 'assets' => $added], [self::TAG, ProductRowRepository::TABLE, PriceRuleRepository::TABLE], self::LIFETIME);
        } catch (\Throwable $e) {
            $this->failed($e);
        }
    }

    public function flush(): void
    {
        try {
            $this->cache()?->flushByTag(self::TAG);
        } catch (\Throwable $e) {
            $this->failed($e);
        }
    }

    private function failed(\Throwable $e): void
    {
        $this->logger?->warning('Search result cache unavailable, searching without it: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
    }

    private function cache(): ?FrontendInterface
    {
        try {
            return $this->cacheManager->getCache(self::CACHE);
        } catch (NoSuchCacheException) {
            return null;
        }
    }
}

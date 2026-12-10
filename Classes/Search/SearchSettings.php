<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Product search of a site ("commerce.search.*"). Connection: own URL/key, else the site's ws_meilisearch settings
 * ("meilisearch.url", "meilisearch.apiKey", "meilisearch.indexPrefix") – one Meilisearch server for pages and products.
 */
final readonly class SearchSettings
{
    /** @param list<int> $productPids */
    public function __construct(
        public bool $enabled,
        public string $url,
        public string $apiKey,
        public string $indexPrefix,
        public array $productPids,
    ) {}

    public static function fromSite(Site $site): self
    {
        $settings = $site->getSettings();
        $url = trim((string)$settings->get('commerce.search.url', '')) ?: trim((string)$settings->get('meilisearch.url', ''));
        $key = trim((string)$settings->get('commerce.search.apiKey', '')) ?: trim((string)$settings->get('meilisearch.apiKey', ''));
        $prefix = trim((string)$settings->get('commerce.search.indexPrefix', '')) ?: (trim((string)$settings->get('meilisearch.indexPrefix', '')) . 'commerce_');
        return new self(
            (bool)$settings->get('commerce.search.enabled', false) && $url !== '',
            $url,
            $key,
            $prefix,
            GeneralUtility::intExplode(',', (string)$settings->get('commerce.search.productPids', ''), true),
        );
    }

    /** Index of a site language: <prefix>products_<site>_<language id> */
    public function indexName(Site $site, int $languageId): string
    {
        return (string)preg_replace('/[^A-Za-z0-9_-]/', '_', $this->indexPrefix . 'products_' . $site->getIdentifier() . '_' . $languageId);
    }
}

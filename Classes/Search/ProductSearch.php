<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use WapplerSystems\Commerce\Catalog\AttributePresenter;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * Queries the product index of a site language. Only uids, total and facet counts come from Meilisearch – prices,
 * stock and texts of the cards are read from the database afterwards (always current).
 *
 * Facets are "disjunctive": the counts of a facet ignore the facet's own selection (ticking "Rot" still shows
 * "Schwarz (3)"), so every active facet costs one extra query.
 */
final readonly class ProductSearch
{
    public function __construct(
        private SearchClientFactory $clients,
        private ProductIndexer $indexer,
        private ProductDocumentBuilder $documents,
        private AttributePresenter $presenter,
        private Context $context,
        private \TYPO3\CMS\Core\Localization\LanguageServiceFactory $languageServiceFactory,
    ) {}

    public function isEnabled(Site $site): bool
    {
        return SearchSettings::fromSite($site)->enabled;
    }

    /** @throws \Throwable when Meilisearch is not reachable – the caller falls back to the database listing */
    public function search(Site $site, SiteLanguage $language, SearchQuery $query, PriceContext $priceContext): SearchResult
    {
        $settings = SearchSettings::fromSite($site);
        $index = $this->clients->client($settings)->index($settings->indexName($site, $language->getLanguageId()));
        $flags = $this->documents->attributeFlags();
        $facetFields = [];
        foreach ($flags as $uid => $attribute) {
            if ($attribute['filterable'] && !in_array($attribute['input'], ['date', 'datetime', 'textarea', 'text'], true)) {
                $facetFields['a_' . $attribute['code']] = $uid;
            }
        }
        $filters = array_intersect_key($query->filters, $facetFields);
        $base = $this->baseFilter($query);

        $params = [
            'filter' => [...$base, ...$this->facetFilters($filters)],
            'facets' => array_keys($facetFields),
            'hitsPerPage' => $query->perPage,
            'page' => $query->page,
            'attributesToRetrieve' => ['id'],
        ];
        $sort = $this->sort($query->sort, $priceContext);
        if ($sort !== []) {
            $params['sort'] = $sort;
        }
        $main = $index->search($query->text, $params);
        $distribution = $main->getFacetDistribution();
        // disjunctive counts for active facets
        foreach (array_keys($filters) as $field) {
            $others = $filters;
            unset($others[$field]);
            $distribution[$field] = $index->search($query->text, [
                'filter' => [...$base, ...$this->facetFilters($others)],
                'facets' => [$field],
                'limit' => 0,
            ])->getFacetDistribution()[$field] ?? [];
        }

        $facets = [];
        foreach ($facetFields as $field => $attributeUid) {
            $values = [];
            $boolean = $flags[$attributeUid]['input'] === 'boolean';
            $label = fn(string $value): string => $boolean ? $this->yesNo($value === 'true', $language) : $value;
            foreach ($distribution[$field] ?? [] as $value => $count) {
                $values[(string)$value] = ['value' => (string)$value, 'label' => $label((string)$value), 'count' => (int)$count, 'selected' => in_array((string)$value, $filters[$field] ?? [], true)];
            }
            // a selected value stays visible with 0 hits
            foreach ($filters[$field] ?? [] as $selected) {
                $values[$selected] ??= ['value' => $selected, 'label' => $label($selected), 'count' => 0, 'selected' => true];
            }
            if ($values !== [] && (count($values) > 1 || isset($filters[$field]))) {
                $facets[] = ['field' => $field, 'label' => $this->presenter->label($attributeUid), 'values' => array_values($values)];
            }
        }
        return new SearchResult(
            array_map(static fn(array $hit) => (int)$hit['id'], $main->getHits()),
            (int)$main->getTotalHits(),
            (int)$main->getPage(),
            max(1, (int)$main->getTotalPages()),
            $facets,
        );
    }

    /** @return list<string|list<string>> */
    private function baseFilter(SearchQuery $query): array
    {
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $filter = ['starttime <= ' . $now, ['endtime = 0', 'endtime > ' . $now]];
        if ($query->storagePids !== []) {
            $filter[] = 'pid IN [' . implode(',', array_map('intval', $query->storagePids)) . ']';
        }
        if ($query->categories !== []) {
            $filter[] = 'categories IN [' . implode(',', array_map('intval', $query->categories)) . ']';
        }
        if ($query->inStockOnly) {
            $filter[] = 'in_stock = true';
        }
        return $filter;
    }

    /** @param array<string, list<string>> $filters @return list<string> */
    private function facetFilters(array $filters): array
    {
        $result = [];
        foreach ($filters as $field => $values) {
            $result[] = $field . ' IN [' . implode(', ', array_map(self::quote(...), $values)) . ']';
        }
        return $result;
    }

    /** @return list<string> */
    private function sort(string $sort, PriceContext $priceContext): array
    {
        return match ($sort) {
            'price_asc' => [$this->priceField($priceContext) . ':asc'],
            'price_desc' => [$this->priceField($priceContext) . ':desc'],
            'title' => ['title:asc'],
            'newest' => ['crdate:desc'],
            'manual' => ['sorting:asc'],
            default => [],
        };
    }

    /** Price field of the customer: the first of his groups with own prices, else the general one. */
    private function priceField(PriceContext $priceContext): string
    {
        $indexed = $this->indexer->priceGroups();
        foreach ($priceContext->customerGroups as $group) {
            if (in_array($group, $indexed, true)) {
                return 'price_g' . $group;
            }
        }
        return 'price_g0';
    }

    private function yesNo(bool $yes, SiteLanguage $language): string
    {
        return $this->languageServiceFactory->createFromSiteLanguage($language)->sL('LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:' . ($yes ? 'yes' : 'no')) ?: ($yes ? 'Yes' : 'No');
    }

    private static function quote(string $value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }
}

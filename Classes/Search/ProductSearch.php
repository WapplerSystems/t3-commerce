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
        private CategoryLabels $categoryLabels,
        private \TYPO3\CMS\Core\Database\ConnectionPool $connectionPool,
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
        $priceField = $this->priceField($priceContext);
        $priceFilter = [];
        if ($query->priceMin !== '') {
            $priceFilter[] = $priceField . ' >= ' . $query->priceMin;
        }
        if ($query->priceMax !== '') {
            $priceFilter[] = $priceField . ' <= ' . $query->priceMax;
        }
        $categoryFilter = $query->categoryFilter !== [] ? ['categories IN [' . implode(',', $query->categoryFilter) . ']'] : [];

        $params = [
            'filter' => [...$base, ...$this->facetFilters($filters), ...$priceFilter, ...$categoryFilter],
            'facets' => [...array_keys($facetFields), 'categories', $priceField],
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
        $stats = $main->getFacetStats()[$priceField] ?? null;
        // disjunctive counts for active facets: every facet counts without its own selection
        foreach (array_keys($filters) as $field) {
            $others = $filters;
            unset($others[$field]);
            $distribution[$field] = $index->search($query->text, [
                'filter' => [...$base, ...$this->facetFilters($others), ...$priceFilter, ...$categoryFilter],
                'facets' => [$field],
                'limit' => 0,
            ])->getFacetDistribution()[$field] ?? [];
        }
        if ($categoryFilter !== []) {
            $distribution['categories'] = $index->search($query->text, [
                'filter' => [...$base, ...$this->facetFilters($filters), ...$priceFilter],
                'facets' => ['categories'],
                'limit' => 0,
            ])->getFacetDistribution()['categories'] ?? [];
        }
        if ($priceFilter !== []) {
            // the range shown is the one without the visitor's own price limits
            $stats = $index->search($query->text, [
                'filter' => [...$base, ...$this->facetFilters($filters), ...$categoryFilter],
                'facets' => [$priceField],
                'limit' => 0,
            ])->getFacetStats()[$priceField] ?? null;
        }

        $facets = [];
        foreach ($facetFields as $field => $attributeUid) {
            $values = [];
            $boolean = $flags[$attributeUid]['input'] === 'boolean';
            $options = in_array($flags[$attributeUid]['input'], ['select', 'multiselect'], true) ? $this->options($attributeUid, $language->getLanguageId()) : [];
            $label = fn(string $value): string => $boolean ? $this->yesNo($value === 'true', $language) : $value;
            foreach ($distribution[$field] ?? [] as $value => $count) {
                $values[(string)$value] = ['value' => (string)$value, 'label' => $label((string)$value), 'count' => (int)$count, 'selected' => in_array((string)$value, $filters[$field] ?? [], true)];
            }
            // a selected value stays visible with 0 hits
            foreach ($filters[$field] ?? [] as $selected) {
                $values[$selected] ??= ['value' => $selected, 'label' => $label($selected), 'count' => 0, 'selected' => true];
            }
            if ($values !== [] && (count($values) > 1 || isset($filters[$field]))) {
                // options: their swatch and the backend order (Meilisearch counts them alphabetically)
                foreach ($values as $key => $value) {
                    $values[$key]['swatch'] = $options[$value['value']]['swatch'] ?? '';
                }
                uasort($values, static fn(array $a, array $b) => [$options[$a['value']]['sorting'] ?? PHP_INT_MAX, $a['label']] <=> [$options[$b['value']]['sorting'] ?? PHP_INT_MAX, $b['label']]);
                $swatches = array_filter($values, static fn(array $v) => $v['swatch'] !== '') === $values;
                $facets[] = ['field' => $field, 'label' => $this->presenter->label($attributeUid), 'values' => array_values($values), 'swatches' => $swatches];
            }
        }
        return new SearchResult(
            array_map(static fn(array $hit) => (int)$hit['id'], $main->getHits()),
            (int)$main->getTotalHits(),
            (int)$main->getPage(),
            max(1, (int)$main->getTotalPages()),
            $facets,
            true,
            $this->categoryFacet($distribution['categories'] ?? [], $query, $language),
            is_array($stats) && isset($stats['min'], $stats['max']) ? ['min' => (float)$stats['min'], 'max' => (float)$stats['max']] : null,
        );
    }

    /**
     * Suggestions while typing: the best product hits and the categories with the most hits for the text.
     *
     * @return array{uids: list<int>, categories: list<array{uid: int, label: string, count: int}>}
     * @throws \Throwable when Meilisearch is not reachable
     */
    public function suggest(Site $site, SiteLanguage $language, string $text, bool $inStockOnly, int $limit = 6): array
    {
        $settings = SearchSettings::fromSite($site);
        $index = $this->clients->client($settings)->index($settings->indexName($site, $language->getLanguageId()));
        $result = $index->search($text, [
            'filter' => $this->baseFilter(new SearchQuery($text, [], [], [], $inStockOnly)),
            'facets' => ['categories'],
            'limit' => $limit,
            'attributesToRetrieve' => ['id'],
        ]);
        $counts = $result->getFacetDistribution()['categories'] ?? [];
        arsort($counts);
        $counts = array_slice($counts, 0, 3, true);
        $titles = $this->categoryLabels->titles(array_map('intval', array_keys($counts)), $language);
        $categories = [];
        foreach ($counts as $uid => $count) {
            if (isset($titles[(int)$uid])) {
                $categories[] = ['uid' => (int)$uid, 'label' => $titles[(int)$uid], 'count' => (int)$count];
            }
        }
        return ['uids' => array_map(static fn(array $hit) => (int)$hit['id'], $result->getHits()), 'categories' => $categories];
    }

    /**
     * Categories of the hits with counts, most hits first. The plugin's own categories are the frame, not a choice:
     * they are left out (a category facet then shows their sub categories and neighbours).
     *
     * @param array<string, int> $distribution
     * @return list<array{value: int, label: string, count: int, selected: bool}>
     */
    /**
     * The options of a select attribute by their label in the language – the index stores labels: swatch and backend
     * order. The translation carries the label, swatch and order are those of the default option.
     *
     * @return array<string, array{swatch: string, sorting: int}>
     */
    private function options(int $attributeUid, int $languageId): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_wscommerce_domain_model_attributeoption');
        $rows = $qb->select('uid', 'label', 'swatch', 'sorting', 'sys_language_uid', 'l10n_parent')
            ->from('tx_wscommerce_domain_model_attributeoption')
            ->where(
                $qb->expr()->eq('attribute', $qb->createNamedParameter($attributeUid, \TYPO3\CMS\Core\Database\Connection::PARAM_INT)),
                $qb->expr()->in('sys_language_uid', $qb->createNamedParameter(array_unique([0, $languageId]), \TYPO3\CMS\Core\Database\Connection::PARAM_INT_ARRAY)),
            )
            ->executeQuery()->fetchAllAssociative();
        $defaults = [];
        $labels = [];
        foreach ($rows as $row) {
            if ((int)$row['sys_language_uid'] === 0) {
                $defaults[(int)$row['uid']] = $row;
                $labels[(int)$row['uid']] ??= (string)$row['label'];
            } elseif ($languageId !== 0) {
                $labels[(int)$row['l10n_parent']] = (string)$row['label'];
            }
        }
        $options = [];
        foreach ($defaults as $uid => $row) {
            $options[$labels[$uid]] = ['swatch' => (string)$row['swatch'], 'sorting' => (int)$row['sorting']];
        }
        return $options;
    }

    private function categoryFacet(array $distribution, SearchQuery $query, SiteLanguage $language): array
    {
        $counts = [];
        foreach ($distribution as $uid => $count) {
            if (!in_array((int)$uid, $query->categories, true)) {
                $counts[(int)$uid] = (int)$count;
            }
        }
        foreach ($query->categoryFilter as $selected) {
            $counts[$selected] ??= 0;
        }
        $titles = $this->categoryLabels->titles(array_keys($counts), $language);
        $values = [];
        foreach ($counts as $uid => $count) {
            if (isset($titles[$uid])) {
                $values[] = ['value' => $uid, 'label' => $titles[$uid], 'count' => $count, 'selected' => in_array($uid, $query->categoryFilter, true)];
            }
        }
        usort($values, static fn(array $a, array $b) => [$b['selected'], $b['count'], $a['label']] <=> [$a['selected'], $a['count'], $b['label']]);
        // a single category that covers every hit does not narrow anything
        return count($values) > 1 || $query->categoryFilter !== [] ? $values : [];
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

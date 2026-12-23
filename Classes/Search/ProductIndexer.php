<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

use Doctrine\DBAL\ArrayParameterType;
use Meilisearch\Client;
use Meilisearch\Exceptions\ApiException;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspect;
use TYPO3\CMS\Core\Context\LanguageAspectFactory;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;
use WapplerSystems\Commerce\Store\StoreScope;

/**
 * Keeps the product indexes (one per site with commerce.search.enabled and language) in sync.
 *
 * - update($uids): (re)index these products everywhere, variants map to their parent; products that are no longer
 *   visible (hidden, deleted, untranslated) are removed from the index.
 * - rebuild(): full index per site language into "<index>_next", then swapped with the live index – no gap for
 *   visitors; the settings (filterable/sortable/searchable from the attribute flags, price fields) are set anew.
 *
 * Start/end times are stored and filtered at query time: a product that starts tomorrow needs no reindex tomorrow.
 */
final class ProductIndexer
{
    private const BATCH = 200;
    private const WAIT_MS = 60000;

    public function __construct(
        private readonly SiteFinder $siteFinder,
        private readonly SearchClientFactory $clients,
        private readonly ProductDocumentBuilder $documents,
        private readonly ConnectionPool $connectionPool,
        private readonly Context $context,
        private readonly LoggerInterface $logger,
        private readonly \WapplerSystems\Commerce\Inventory\StockRepository $stocks,
        private readonly \WapplerSystems\Commerce\Pricing\PriceGroups $priceGroups,
        private readonly RebuildGuard $guard,
        private readonly SearchResultCache $resultCache,
    ) {}

    /** @return list<Site> sites with product search */
    public function sites(): array
    {
        return array_values(array_filter($this->siteFinder->getAllSites(), static fn(Site $site) => SearchSettings::fromSite($site)->enabled));
    }

    /** @var list<string> sites the last rebuild() left to a rebuild already running */
    private array $skipped = [];

    /** @return int documents written */
    public function rebuild(?Site $only = null): int
    {
        $count = 0;
        $this->skipped = [];
        foreach ($only !== null ? [$only] : $this->sites() as $site) {
            // one rebuild per site at a time; a second one only marks the site, the running one builds once more
            $written = $this->guard->run($site->getIdentifier(), fn(): int => $this->rebuildSite($site));
            if ($written === null) {
                $this->skipped[] = $site->getIdentifier();
                $this->logger->info('Search rebuild of site {site} already running, it will pick up the changes', ['site' => $site->getIdentifier()]);
            }
            $count += (int)$written;
        }
        $this->resultCache->flush();
        return $count;
    }

    /** @return list<string> identifiers of the sites the last rebuild() left to a rebuild already running */
    public function skippedSites(): array
    {
        return $this->skipped;
    }

    /** Full rebuild of one site (every language) into "<index>_next", swapped live. Only inside RebuildGuard::run(). */
    private function rebuildSite(Site $site): int
    {
        $count = 0;
        $settings = SearchSettings::fromSite($site);
        $client = $this->clients->client($settings);
        foreach ($site->getLanguages() as $language) {
            $live = $settings->indexName($site, $language->getLanguageId());
            $next = $live . '_next';
            $this->dropIndex($client, $next);
            $client->waitForTask($client->createIndex($next, ['primaryKey' => 'id'])['taskUid'], self::WAIT_MS);
            $this->wait($client, $client->index($next)->updateSettings($this->indexSettings($site, $language)));
            $count += $this->inStore($site, $language, function () use ($client, $next, $language, $settings, $site) {
                $written = 0;
                foreach (array_chunk($this->loadRows($settings, null, $site), self::BATCH) as $rows) {
                    $documents = $this->documents->build($rows, $language->getLanguageId(), $this->priceGroups());
                    if ($documents !== []) {
                        $this->wait($client, $client->index($next)->addDocuments($documents, 'id'));
                        $written += count($documents);
                    }
                }
                return $written;
            });
            if (!$this->exists($client, $live)) {
                $client->waitForTask($client->createIndex($live, ['primaryKey' => 'id'])['taskUid'], self::WAIT_MS);
            }
            $this->wait($client, $client->swapIndexes([[$live, $next]]));
            $this->dropIndex($client, $next);
        }
        return $count;
    }

    /**
     * @param list<int> $uids product uids (variants allowed)
     * @return int documents written
     */
    public function update(array $uids): int
    {
        $uids = $this->topLevel($uids);
        if ($uids === []) {
            return 0;
        }
        $count = 0;
        foreach ($this->sites() as $site) {
            // a running rebuild is about to replace the live index: it has to take these products too
            $this->guard->noteChange($site->getIdentifier());
            $settings = SearchSettings::fromSite($site);
            $client = $this->clients->client($settings);
            foreach ($site->getLanguages() as $language) {
                $index = $settings->indexName($site, $language->getLanguageId());
                if (!$this->exists($client, $index)) {
                    continue; // never built: the next rebuild takes everything
                }
                $count += $this->inStore($site, $language, function () use ($client, $index, $language, $settings, $uids, $site) {
                    $rows = $this->loadRows($settings, $uids, $site);
                    $documents = $this->documents->build($rows, $language->getLanguageId(), $this->priceGroups());
                    if ($documents !== []) {
                        $this->wait($client, $client->index($index)->addDocuments($documents, 'id'));
                    }
                    $gone = array_values(array_diff($uids, array_map(static fn(array $d) => (int)$d['id'], $documents)));
                    if ($gone !== []) {
                        $this->wait($client, $client->index($index)->deleteDocuments(['filter' => 'id IN [' . implode(',', $gone) . ']']));
                    }
                    return count($documents);
                });
            }
        }
        // the page cache was flushed when the products changed – results cached until the index caught up go now
        $this->resultCache->flush();
        return $count;
    }

    /**
     * Index settings: price fields of every customer group with own prices, attribute roles from their flags.
     *
     * @return array<string, mixed>
     */
    public function indexSettings(?Site $site = null, ?\TYPO3\CMS\Core\Site\Entity\SiteLanguage $language = null): array
    {
        $filterable = ['categories', 'pid', 'product_type', 'in_stock', 'starttime', 'endtime', 'id'];
        $sortable = ['title', 'sorting', 'crdate'];
        $searchable = ['title', 'sku', 'category_titles'];
        foreach ($this->priceGroups() as $group) {
            $filterable[] = 'price_g' . $group;
            $sortable[] = 'price_g' . $group;
        }
        foreach ($this->documents->attributeFlags() as $attribute) {
            $field = 'a_' . $attribute['code'];
            if ($attribute['filterable']) {
                $filterable[] = $field;
            }
            if ($attribute['sortable']) {
                $sortable[] = $field;
            }
            if ($attribute['searchable']) {
                $searchable[] = $field;
            }
        }
        return [
            'filterableAttributes' => $filterable,
            'sortableAttributes' => $sortable,
            // attribute fields first, the long description text last (lowest weight)
            'searchableAttributes' => [...$searchable, 'description'],
            'faceting' => ['maxValuesPerFacet' => 200, 'sortFacetValuesBy' => ['*' => 'alpha']],
            'pagination' => ['maxTotalHits' => 10000],
            ...$this->vocabulary($site, $language),
        ];
    }

    /**
     * Synonyms and stop words of the site for one language index (SearchVocabulary). Empty lists reset them.
     *
     * @return array{synonyms?: array<string, list<string>>, stopWords?: list<string>}
     */
    private function vocabulary(?Site $site, ?\TYPO3\CMS\Core\Site\Entity\SiteLanguage $language): array
    {
        if ($site === null || $language === null) {
            return [];
        }
        $code = $language->getLocale()->getLanguageCode();
        $settings = $site->getSettings();
        $synonyms = SearchVocabulary::synonyms((string)$settings->get('commerce.search.synonyms', ''), $code);
        return [
            // Meilisearch wants an object, also when empty
            'synonyms' => $synonyms === [] ? new \stdClass() : $synonyms,
            'stopWords' => SearchVocabulary::stopWords((string)$settings->get('commerce.search.stopWords', ''), $code),
        ];
    }

    /**
     * Only the index settings (synonyms, stop words, attribute roles) of every language index – after changing the
     * synonyms or stop words, no documents need to be written again.
     *
     * @return int indexes updated
     */
    public function updateSettings(?Site $only = null): int
    {
        $count = 0;
        foreach ($only !== null ? [$only] : $this->sites() as $site) {
            $settings = SearchSettings::fromSite($site);
            $client = $this->clients->client($settings);
            foreach ($site->getLanguages() as $language) {
                $index = $settings->indexName($site, $language->getLanguageId());
                if ($this->exists($client, $index)) {
                    $this->wait($client, $client->index($index)->updateSettings($this->indexSettings($site, $language)));
                    $count++;
                }
            }
        }
        $this->resultCache->flush();
        return $count;
    }

    /** @return list<int> customer groups with own prices (0 = guests), see PriceGroups */
    public function priceGroups(): array
    {
        return $this->priceGroups->all();
    }

    /**
     * Visible top-level products (not hidden, not deleted; start/end times are kept as fields), overlaid to the
     * language of the context; untranslated products keep the default language (mixed).
     *
     * @param list<int>|null $uids
     * @return list<array<string, mixed>>
     */
    private function loadRows(SearchSettings $settings, ?array $uids, Site $site): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(ProductRowRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction())->add(new HiddenRestriction());
        $qb->select('*')->from(ProductRowRepository::TABLE)
            ->where($qb->expr()->in('sys_language_uid', [0, -1]), $qb->expr()->eq('parent', 0), $qb->expr()->in('visibility', \WapplerSystems\Commerce\Product\Visibility::inSearch()))
            ->orderBy('uid');
        if ($uids !== null) {
            $qb->andWhere($qb->expr()->in('uid', $qb->createNamedParameter($uids, ArrayParameterType::INTEGER)));
        }
        $qb->andWhere(StoreScope::constraint($qb, $site->getIdentifier()));
        if ($settings->productPids !== []) {
            $pids = GeneralUtility::makeInstance(PageRepository::class)->getPageIdsRecursive($settings->productPids, 9);
            $qb->andWhere($qb->expr()->in('pid', $qb->createNamedParameter($pids, ArrayParameterType::INTEGER)));
        }
        $rows = $this->stocks->applyToRows($qb->executeQuery()->fetchAllAssociative(), $site->getIdentifier());
        $language = $this->context->getAspect('language');
        if (!$language instanceof LanguageAspect || $language->getContentId() === 0) {
            return $rows;
        }
        $mixed = new LanguageAspect($language->getId(), $language->getContentId(), LanguageAspect::OVERLAYS_MIXED, $language->getFallbackChain());
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $this->context);
        $result = [];
        foreach ($rows as $row) {
            $overlaid = $pageRepository->getLanguageOverlay(ProductRowRepository::TABLE, $row, $mixed);
            if ($overlaid !== null) {
                $result[] = array_replace($row, $overlaid, ['uid' => $row['uid']]);
            }
        }
        return $result;
    }

    /** @param list<int> $uids @return list<int> parents of variants, the rest as is */
    private function topLevel(array $uids): array
    {
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
        if ($uids === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(ProductRowRepository::TABLE);
        $qb->getRestrictions()->removeAll();
        $rows = $qb->select('uid', 'parent', 'l10n_parent')->from(ProductRowRepository::TABLE)
            ->where($qb->expr()->in('uid', $qb->createNamedParameter($uids, ArrayParameterType::INTEGER)))
            ->executeQuery()->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            // a translation stands for its default-language record
            $result[] = (int)$row['parent'] ?: ((int)$row['l10n_parent'] ?: (int)$row['uid']);
        }
        return array_values(array_unique([...$result, ...array_diff($uids, array_map(static fn(array $r) => (int)$r['uid'], $rows))]));
    }

    /**
     * Runs $callback in the language and store of a site: overlays, prices (site prices, site rules) and stock
     * of that store.
     *
     * @template T @param callable(): T $callback @return T
     */
    private function inStore(Site $site, SiteLanguage $language, callable $callback): mixed
    {
        $previous = $this->context->getAspect('language');
        $this->context->setAspect('language', LanguageAspectFactory::createFromSiteLanguage($language));
        try {
            return StoreScope::with($this->context, $site->getIdentifier(), $language->getLanguageId(), $callback);
        } finally {
            $this->context->setAspect('language', $previous);
        }
    }

    private function wait(Client $client, array $task): void
    {
        $result = $client->waitForTask($task['taskUid'], self::WAIT_MS);
        if (($result['status'] ?? '') === 'failed') {
            throw new \RuntimeException('Meilisearch task failed: ' . json_encode($result['error'] ?? $result), 1765900001);
        }
    }

    private function exists(Client $client, string $index): bool
    {
        try {
            $client->getIndex($index);
            return true;
        } catch (ApiException $e) {
            if ($e->httpStatus === 404) {
                return false;
            }
            throw $e;
        }
    }

    private function dropIndex(Client $client, string $index): void
    {
        if ($this->exists($client, $index)) {
            $this->wait($client, $client->deleteIndex($index));
        }
    }
}

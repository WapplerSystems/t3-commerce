<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog;

use WapplerSystems\Commerce\Product\Visibility;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspect;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendRestrictionContainer;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Store\StoreScope;

/**
 * Frontend reads of products: visibility from the context (hidden/start/end, preview for backend users) and the
 * language overlay of the current site language. Rows are default-language rows with the translated fields laid
 * over them – "uid" stays the default uid (values, prices, relations are keyed by it), "_LOCALIZED_UID" is the
 * translation. In strict language mode untranslated products are left out, also in the count.
 *
 * Variants (simple products with a parent) are never listed on their own; they show up on their parent.
 * Store scope: only products sold in the current site ("sites" empty or containing it); "stock" is the quantity in
 * the store's stock (StockRepository).
 */
final class CatalogRepository
{
    private const TABLE = ProductRowRepository::TABLE;
    private const CATEGORY_MM = 'sys_category_record_mm';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly Context $context,
        private readonly \WapplerSystems\Commerce\ProductType\ProductTypeRegistry $types,
        private readonly \Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher,
        private readonly \WapplerSystems\Commerce\Inventory\StockRepository $stocks,
    ) {}

    public function count(CatalogQuery $query): int
    {
        $qb = $this->listingQueryBuilder($query);
        return (int)$qb->count('p.uid')->executeQuery()->fetchOne();
    }

    /** @return list<array<string, mixed>> overlaid rows */
    public function find(CatalogQuery $query, int $limit, int $offset = 0): array
    {
        $qb = $this->listingQueryBuilder($query)->select('p.*')->setMaxResults($limit)->setFirstResult($offset);
        match ($query->orderBy) {
            CatalogQuery::ORDER_TITLE => $qb->orderBy('p.title')->addOrderBy('p.uid'),
            CatalogQuery::ORDER_NEWEST => $qb->orderBy('p.crdate', 'DESC')->addOrderBy('p.uid', 'DESC'),
            default => $qb->orderBy('p.sorting')->addOrderBy('p.uid'),
        };
        return $this->overlay($qb->executeQuery()->fetchAllAssociative());
    }

    /**
     * A visible product, overlaid; null if missing, hidden or not translated in strict mode.
     * $includeVariants: also variants (cart lines), otherwise only listable products (detail page).
     */
    /**
     * Visible products by uid, in the given order (search results); missing or no longer visible ones are skipped.
     *
     * @param list<int> $uids
     * @return list<array<string, mixed>>
     */
    public function findByUids(array $uids, bool $includeVariants = false): array
    {
        if ($uids === []) {
            return [];
        }
        $qb = $this->baseQueryBuilder(variants: $includeVariants);
        $qb->select('p.*')->andWhere($qb->expr()->in('p.uid', $qb->createNamedParameter($uids, ArrayParameterType::INTEGER)));
        $rows = [];
        foreach ($this->overlay($qb->executeQuery()->fetchAllAssociative()) as $row) {
            $rows[(int)$row['uid']] = $row;
        }
        return array_values(array_filter(array_map(static fn(int $uid) => $rows[$uid] ?? null, $uids)));
    }

    public function findByUid(int $uid, bool $includeVariants = false): ?array
    {
        $qb = $this->baseQueryBuilder(variants: $includeVariants);
        $qb->select('p.*')->andWhere($qb->expr()->eq('p.uid', $qb->createNamedParameter($uid, Connection::PARAM_INT)));
        return $this->overlay($qb->executeQuery()->fetchAllAssociative())[0] ?? null;
    }

    /** @return list<array<string, mixed>> overlaid variants of a configurable product, in sorting order */
    public function findVariants(int $parent): array
    {
        $qb = $this->baseQueryBuilder(variants: true);
        $qb->select('p.*')
            ->andWhere($qb->expr()->eq('p.parent', $qb->createNamedParameter($parent, Connection::PARAM_INT)))
            ->orderBy('p.sorting');
        return $this->overlay($qb->executeQuery()->fetchAllAssociative());
    }

    /**
     * @param 'related'|'upsell'|'crosssell'|'grouped' $linkType
     * @return list<array<string, mixed>> overlaid rows in link order, plus "_link_qty"
     */
    public function findLinked(int $product, string $linkType): array
    {
        $qb = $this->baseQueryBuilder(variants: true);
        $qb->select('p.*', 'l.default_qty AS _link_qty')
            ->join('p', ProductRowRepository::LINK_TABLE, 'l', $qb->expr()->eq('l.linked_product', $qb->quoteIdentifier('p.uid')))
            ->andWhere(
                $qb->expr()->eq('l.product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->eq('l.link_type', $qb->createNamedParameter($linkType)),
            )
            ->orderBy('l.sorting');
        if ($linkType !== 'grouped') {
            // related / up-sell / cross-sell link to product pages; parts of a grouped product may have none
            $qb->andWhere($qb->expr()->neq('p.visibility', Visibility::NOT_INDIVIDUALLY));
        }
        return $this->overlay($qb->executeQuery()->fetchAllAssociative());
    }

    private function listingQueryBuilder(CatalogQuery $query): QueryBuilder
    {
        $qb = $this->baseQueryBuilder();
        // listings show what is visible in the catalog (not search-only products, not bundle / grouped parts)
        $qb->andWhere($qb->expr()->in('p.visibility', Visibility::inCatalog()));
        if ($query->storagePids !== []) {
            $qb->andWhere($qb->expr()->in('p.pid', $qb->createNamedParameter($query->storagePids, ArrayParameterType::INTEGER)));
        }
        if ($query->categories !== []) {
            $sub = $this->connectionPool->getQueryBuilderForTable(self::CATEGORY_MM);
            $sub->select('mm.uid_foreign')
                ->from(self::CATEGORY_MM, 'mm')
                ->where(
                    $sub->expr()->eq('mm.tablenames', $qb->createNamedParameter(self::TABLE)),
                    $sub->expr()->eq('mm.fieldname', $qb->createNamedParameter('categories')),
                    $sub->expr()->in('mm.uid_local', $qb->createNamedParameter($query->categories, ArrayParameterType::INTEGER)),
                );
            $qb->andWhere($qb->expr()->in('p.uid', $sub->getSQL()));
        }
        if ($query->hideSoldOut) {
            $qb->andWhere($this->availableConstraint($qb));
        }
        $this->eventDispatcher->dispatch(new Event\ModifyCatalogQueryEvent($qb, $query));
        return $qb;
    }

    /**
     * Can be bought as far as stock goes: types without own stock (grouped, bundle, downloadable, virtual) always;
     * types with own stock if stock > 0 or backorders; configurable if a visible variant is available.
     */
    private function availableConstraint(QueryBuilder $qb): string
    {
        $ownStock = array_keys(array_filter($this->types->all(), static fn($type) => $type->hasOwnStock()));
        $variants = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $variants->setRestrictions(GeneralUtility::makeInstance(FrontendRestrictionContainer::class, $this->context));
        $site = StoreScope::site($this->context);
        $variants->select('v.parent')->from(self::TABLE, 'v')->where(
            $variants->expr()->gt('v.parent', 0),
            $this->stocks->availableConstraint($variants, $site, 'v'),
        );
        return (string)$qb->expr()->or(
            $qb->expr()->and(
                $qb->expr()->notIn('p.product_type', $qb->createNamedParameter([...$ownStock, 'configurable'], ArrayParameterType::STRING)),
            ),
            $qb->expr()->and(
                $qb->expr()->in('p.product_type', $qb->createNamedParameter($ownStock, ArrayParameterType::STRING)),
                $this->stocks->availableConstraint($qb, $site, 'p'),
            ),
            $qb->expr()->and(
                $qb->expr()->eq('p.product_type', $qb->createNamedParameter('configurable')),
                $qb->expr()->in('p.uid', $variants->getSQL()),
            ),
        );
    }

    /** Default-language rows the visitor may see; $variants = false excludes variants. */
    private function baseQueryBuilder(bool $variants = false): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->setRestrictions(GeneralUtility::makeInstance(FrontendRestrictionContainer::class, $this->context));
        $qb->from(self::TABLE, 'p')->where($qb->expr()->in('p.sys_language_uid', [0, -1]));
        if (!$variants) {
            $qb->andWhere($qb->expr()->eq('p.parent', 0));
        }
        $site = StoreScope::site($this->context);
        if ($site !== '') {
            // not sold in this store: neither listed nor shown nor sold (variants follow their parent)
            $qb->andWhere(StoreScope::constraint($qb, $site, 'p', true));
        }
        $language = $this->languageAspect();
        if ($language->getContentId() > 0 && in_array($language->getOverlayType(), [LanguageAspect::OVERLAYS_ON, LanguageAspect::OVERLAYS_ON_WITH_FLOATING], true)) {
            // strict: only products with a visible translation (all-languages records count as translated)
            $sub = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
            $sub->setRestrictions(GeneralUtility::makeInstance(FrontendRestrictionContainer::class, $this->context));
            $sub->select('t.l10n_parent')
                ->from(self::TABLE, 't')
                ->where($sub->expr()->eq('t.sys_language_uid', $qb->createNamedParameter($language->getContentId(), Connection::PARAM_INT)));
            $qb->andWhere($qb->expr()->or(
                $qb->expr()->eq('p.sys_language_uid', -1),
                $qb->expr()->in('p.uid', $sub->getSQL()),
            ));
        }
        return $qb;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function overlay(array $rows): array
    {
        // quantity of the current store's stock (simplified MSI)
        $rows = $this->stocks->applyToRows($rows, StoreScope::site($this->context));
        $language = $this->languageAspect();
        if ($language->getContentId() === 0 || $rows === []) {
            return $rows;
        }
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $this->context);
        $result = [];
        foreach ($rows as $row) {
            $overlaid = $pageRepository->getLanguageOverlay(self::TABLE, $row, $language);
            if ($overlaid !== null) {
                // keep the default uid and the extra columns of the query (link quantity)
                $result[] = array_replace($row, $overlaid, ['uid' => $row['uid']]);
            }
        }
        return $result;
    }

    private function languageAspect(): LanguageAspect
    {
        return $this->context->getAspect('language');
    }
}

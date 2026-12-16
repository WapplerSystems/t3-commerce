<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Attribute\BackendType;
use WapplerSystems\Commerce\Catalog\AttributePresenter;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Search documents of products in the language of the current context (the indexer switches it):
 *
 * id, title, sku (+ variant SKUs), product_type, pid, sorting, crdate, starttime, endtime, categories (uids),
 * category_titles, in_stock, price_g<group> (display price per customer group, 0 = guests/no special group) and
 * a_<attribute code> for attributes flagged filterable, searchable or sortable – options as labels, a configurable
 * product with the values of all its variants (colour "Rot", "Schwarz" → both match).
 *
 * Prices and stock use the same logic as the product cards (ProductViewFactory), so index and display agree.
 */
final readonly class ProductDocumentBuilder
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private ProductViewFactory $views,
        private CatalogRepository $catalog,
        private ValueRepository $values,
        private AttributeDefinitionRepository $definitions,
        private AttributePresenter $presenter,
    ) {}

    /**
     * @param list<array<string, mixed>> $rows product rows (default language uid, overlaid)
     * @param list<int> $groups customer groups with own prices (0 = guests)
     * @return list<array<string, mixed>>
     */
    public function build(array $rows, int $languageId, array $groups): array
    {
        if ($rows === []) {
            return [];
        }
        $uids = array_map(static fn(array $row) => (int)$row['uid'], $rows);
        $attributes = $this->indexedAttributes();
        $variants = [];
        foreach ($rows as $row) {
            if ($row['product_type'] === 'configurable') {
                $variants[(int)$row['uid']] = $this->catalog->findVariants((int)$row['uid']);
            }
        }
        $variantUids = array_merge([], ...array_map(static fn(array $list) => array_map(static fn(array $v) => (int)$v['uid'], $list), array_values($variants)));
        $values = $this->values->findForProducts([...$uids, ...$variantUids], $languageId);
        $categories = $this->categories($uids);

        $prices = [];
        foreach ($groups as $group) {
            // computed live: the price index may be updated after the search index by the same message
            foreach ($this->views->cards($rows, new PriceContext($group > 0 ? [$group] : []), true) as $card) {
                $prices[$card->uid]['price_g' . $group] = $card->price !== null ? (float)$card->price->amount->toDecimalString(2) : null;
                $prices[$card->uid]['in_stock'] = $card->inStock;
            }
        }

        $documents = [];
        foreach ($rows as $row) {
            $uid = (int)$row['uid'];
            $own = [$uid];
            $skus = [(string)$row['sku']];
            foreach ($variants[$uid] ?? [] as $variant) {
                $own[] = (int)$variant['uid'];
                $skus[] = (string)$variant['sku'];
            }
            $document = [
                'id' => $uid,
                'title' => (string)$row['title'],
                'sku' => array_values(array_unique(array_filter($skus))),
                'product_type' => (string)$row['product_type'],
                'pid' => (int)$row['pid'],
                'sorting' => (int)$row['sorting'],
                'crdate' => (int)$row['crdate'],
                'starttime' => (int)$row['starttime'],
                'endtime' => (int)$row['endtime'],
                'categories' => array_keys($categories[$uid] ?? []),
                'category_titles' => array_values($categories[$uid] ?? []),
                // plain text of short description and description (searchable with the lowest weight)
                'description' => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(($row['short_description'] ?? '') . ' ' . ($row['description'] ?? '')), ENT_QUOTES | ENT_HTML5))),
            ] + ($prices[$uid] ?? ['in_stock' => false]);
            foreach ($attributes as $attributeUid => $code) {
                $collected = [];
                foreach ($own as $productUid) {
                    if (array_key_exists($attributeUid, $values[$productUid] ?? [])) {
                        $collected = [...$collected, ...$this->indexValue($attributeUid, $values[$productUid][$attributeUid])];
                    }
                }
                if ($collected !== []) {
                    $collected = array_values(array_unique($collected, SORT_REGULAR));
                    $document['a_' . $code] = count($collected) === 1 ? $collected[0] : $collected;
                }
            }
            $documents[] = $document;
        }
        return $documents;
    }

    /**
     * Attributes in the index: uid => code, with their roles.
     *
     * @return array<int, string>
     */
    public function indexedAttributes(): array
    {
        return array_map(static fn(array $a) => $a['code'], $this->attributeFlags());
    }

    /** @return array<int, array{code: string, filterable: bool, searchable: bool, sortable: bool, input: string}> */
    public function attributeFlags(): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(AttributeDefinitionRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $result = [];
        foreach ($qb->select('uid', 'code', 'frontend_input', 'is_filterable', 'is_searchable', 'is_sortable')
            ->from(AttributeDefinitionRepository::TABLE)
            ->where($qb->expr()->in('sys_language_uid', [0, -1]))
            ->executeQuery()->fetchAllAssociative() as $row) {
            if ($row['is_filterable'] || $row['is_searchable'] || $row['is_sortable']) {
                $result[(int)$row['uid']] = [
                    'code' => (string)preg_replace('/[^a-z0-9_]/', '_', strtolower((string)$row['code'])),
                    'filterable' => (bool)$row['is_filterable'],
                    'searchable' => (bool)$row['is_searchable'],
                    'sortable' => (bool)$row['is_sortable'],
                    'input' => (string)$row['frontend_input'],
                ];
            }
        }
        return $result;
    }

    /** @return list<string|int|float|bool> */
    private function indexValue(int $attributeUid, mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        $definition = $this->definitions->get($attributeUid);
        return match (true) {
            $definition->backendType === BackendType::Option => array_values(array_filter(array_map(
                fn($option) => $this->presenter->option((int)$option)?->label,
                (array)$value
            ))),
            $definition->isBoolean() => [(bool)$value],
            $value instanceof \DateTimeInterface => [$value->getTimestamp()],
            in_array($definition->backendType, [BackendType::Int, BackendType::Decimal], true) => [(float)$value],
            default => [mb_substr((string)$value, 0, 2000)],
        };
    }

    /**
     * @param list<int> $products
     * @return array<int, array<int, string>> product uid => category uid => title (current language, default as fallback)
     */
    private function categories(array $products): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category');
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('mm.uid_foreign', 'c.uid', 'c.title')
            ->from('sys_category_record_mm', 'mm')
            ->join('mm', 'sys_category', 'c', $qb->expr()->eq('c.uid', $qb->quoteIdentifier('mm.uid_local')))
            ->where(
                $qb->expr()->eq('mm.tablenames', $qb->createNamedParameter(ProductRowRepository::TABLE)),
                $qb->expr()->eq('mm.fieldname', $qb->createNamedParameter('categories')),
                $qb->expr()->in('mm.uid_foreign', $qb->createNamedParameter($products, ArrayParameterType::INTEGER)),
            )
            ->executeQuery()->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['uid_foreign']][(int)$row['uid']] = (string)$row['title'];
        }
        return $result;
    }
}

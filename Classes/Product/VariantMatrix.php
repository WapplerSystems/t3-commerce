<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Product;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use WapplerSystems\Commerce\Attribute\AttributeSetRepository;
use WapplerSystems\Commerce\Catalog\AttributePresenter;

/**
 * The variants of a configurable product with their axis values (the variant-axis attributes of its set), for the
 * backend: the matrix of the product module and the variant overview in the product form. Two axes also as a grid
 * (rows × columns, in the order of the option lists). Hidden variants are included, deleted ones not.
 */
final readonly class VariantMatrix
{
    private const TABLE = ProductRowRepository::TABLE;
    private const OPTION_VALUES = 'tx_wscommerce_product_value_option';

    public function __construct(
        private ConnectionPool $connectionPool,
        private AttributeSetRepository $sets,
        private AttributePresenter $presenter,
    ) {}

    /**
     * @param array<string, mixed> $parent product row
     * @param (\Closure(array<string, mixed>): array<string, mixed>)|null $extra further values per variant (URLs)
     * @return array{axes: list<string>, variants: list<array<string, mixed>>, grid: array<string, mixed>|null}
     */
    public function build(array $parent, ?\Closure $extra = null): array
    {
        $axes = array_values(array_filter($this->sets->getAttributeUids((int)$parent['attribute_set']), $this->presenter->isVariantAxis(...)));
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $children = $qb->select('*')->from(self::TABLE)
            ->where($qb->expr()->eq('parent', $qb->createNamedParameter((int)$parent['uid'], Connection::PARAM_INT)), $qb->expr()->in('sys_language_uid', [0, -1]))
            ->orderBy('sorting')->addOrderBy('uid')
            ->executeQuery()->fetchAllAssociative();
        $values = $this->axisValues(array_map(static fn(array $c) => (int)$c['uid'], $children), $axes);
        // in the order of the option lists (first axis first), like the matrix – not in the order of creation
        usort($children, function (array $a, array $b) use ($values, $axes): int {
            foreach ($axes as $axis) {
                $order = $this->presenter->optionPosition($values[(int)$a['uid']][$axis] ?? 0) <=> $this->presenter->optionPosition($values[(int)$b['uid']][$axis] ?? 0);
                if ($order !== 0) {
                    return $order;
                }
            }
            return (int)$a['uid'] <=> (int)$b['uid'];
        });
        $cell = fn(array $c) => [
            'uid' => (int)$c['uid'],
            'sku' => (string)$c['sku'],
            'price' => number_format((float)$c['price'], 2, '.', ''),
            'specialPrice' => $c['special_price'] !== null ? number_format((float)$c['special_price'], 2, '.', '') : '',
            'stock' => (int)$c['stock'],
            'hidden' => (bool)$c['hidden'],
            'options' => array_map(fn(int $axis) => $this->presenter->option($values[(int)$c['uid']][$axis] ?? 0)?->label ?? '–', $axes),
        ] + ($extra !== null ? $extra($c) : []);

        $grid = null;
        if (count($axes) === 2) {
            $rowsOf = $colsOf = $cells = [];
            foreach ($children as $child) {
                [$r, $c] = [$values[(int)$child['uid']][$axes[0]] ?? 0, $values[(int)$child['uid']][$axes[1]] ?? 0];
                $rowsOf[$r] = $this->presenter->option($r)?->label ?? '–';
                $colsOf[$c] = $this->presenter->option($c)?->label ?? '–';
                $cells[$r][$c] = $cell($child);
            }
            $byPosition = fn(int $a, int $b) => $this->presenter->optionPosition($a) <=> $this->presenter->optionPosition($b);
            uksort($rowsOf, $byPosition);
            uksort($colsOf, $byPosition);
            $grid = ['rowAxis' => $this->presenter->label($axes[0]), 'colAxis' => $this->presenter->label($axes[1]), 'rows' => [], 'columns' => array_values($colsOf)];
            foreach ($rowsOf as $r => $label) {
                $grid['rows'][] = ['label' => $label, 'cells' => array_map(static fn($c) => $cells[$r][$c] ?? null, array_keys($colsOf))];
            }
        }
        return ['axes' => array_map($this->presenter->label(...), $axes), 'variants' => array_map($cell, $children), 'grid' => $grid];
    }

    /**
     * @param list<int> $variants
     * @param list<int> $axes
     * @return array<int, array<int, int>> variant => axis => option
     */
    private function axisValues(array $variants, array $axes): array
    {
        if ($variants === [] || $axes === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::OPTION_VALUES);
        $rows = $qb->select('product', 'attribute', 'option_uid')->from(self::OPTION_VALUES)
            ->where(
                $qb->expr()->in('product', $qb->createNamedParameter($variants, ArrayParameterType::INTEGER)),
                $qb->expr()->in('attribute', $qb->createNamedParameter($axes, ArrayParameterType::INTEGER)),
                $qb->expr()->eq('site', $qb->createNamedParameter('')),
            )
            ->executeQuery()->fetchAllAssociative();
        $values = [];
        foreach ($rows as $row) {
            $values[(int)$row['product']][(int)$row['attribute']] = (int)$row['option_uid'];
        }
        return $values;
    }
}

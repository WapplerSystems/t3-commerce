<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Store;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;

/**
 * Reading and switching the current store (site identifier) on the context.
 *
 * Site-scoped records (price rules, products, prices, stocks) carry a comma list "sites"; empty = all sites
 * (Magento: "All Websites"). Without a current store (backend, CLI) every record applies.
 */
final class StoreScope
{
    public static function site(Context $context): string
    {
        return $context->hasAspect(StoreAspect::NAME) ? (string)$context->getPropertyFromAspect(StoreAspect::NAME, 'site', '') : '';
    }

    /** Runs $callback with $site as the current store and restores the previous one afterwards. */
    public static function with(Context $context, string $site, int $languageId, callable $callback): mixed
    {
        $previous = $context->hasAspect(StoreAspect::NAME) ? $context->getAspect(StoreAspect::NAME) : null;
        $context->setAspect(StoreAspect::NAME, new StoreAspect($site, $languageId));
        try {
            return $callback();
        } finally {
            $context->setAspect(StoreAspect::NAME, $previous ?? new StoreAspect());
        }
    }

    /** @return list<string> site identifiers of a "sites" field */
    public static function parse(string|array|null $sites): array
    {
        if (is_array($sites)) {
            $sites = implode(',', $sites);
        }
        return array_values(array_unique(array_filter(array_map('trim', explode(',', (string)$sites)), static fn(string $s) => $s !== '')));
    }

    /**
     * SQL condition "sold in $site" on a "sites" column: empty or containing the identifier.
     * $exemptVariants: rows with a parent (variants) follow their parent and always pass.
     */
    public static function constraint(QueryBuilder $qb, string $site, string $alias = '', bool $exemptVariants = false): string
    {
        $prefix = $alias !== '' ? $alias . '.' : '';
        $parts = [
            $qb->expr()->eq($prefix . 'sites', $qb->createNamedParameter('')),
            $qb->expr()->inSet($prefix . 'sites', $qb->createNamedParameter($site)),
        ];
        if ($exemptVariants) {
            $parts[] = $qb->expr()->gt($prefix . 'parent', 0);
        }
        return (string)$qb->expr()->or(...$parts);
    }

    /** Does a record with this "sites" value apply in $site? Empty list or no current store = yes. */
    public static function applies(string|array|null $sites, string $site): bool
    {
        $list = self::parse($sites);
        return $list === [] || $site === '' || in_array($site, $list, true);
    }
}

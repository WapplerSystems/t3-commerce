<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing;

use Doctrine\DBAL\ArrayParameterType;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use WapplerSystems\Commerce\Pricing\Event\ModifyCalculatedPriceEvent;
use WapplerSystems\Commerce\Promotion\CatalogRuleApplier;

/**
 * Unit price of a product with its own price (simple, virtual, downloadable, variant of a configurable).
 *
 * Candidates: base price, special price (within its period), every tier price that matches the customer's groups (or "all", group 0)
 * and the quantity. The CHEAPEST wins – reductions do not stack (Magento behaviour). Tier "discount" is a
 * percentage off the base price. Catalog price rules (CatalogRuleApplier) add one more candidate (source "rule").
 *
 * Store scope (Magento price scope "website"): a store price of the current site replaces base AND special price –
 * it is the complete price set in that site's currency, a missing special price there means none. Tier prices of
 * that site and those for all sites ('') apply; without a store (backend, CLI) only the global ones.
 */
final class PriceCalculator
{
    private const TIER_TABLE = 'tx_wscommerce_domain_model_tierprice';

    /** @var array<int, list<array<string, mixed>>> product => all its tier prices, while primed (see primeTierPrices) */
    private array $tiers = [];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly CatalogRuleApplier $catalogRules,
        private readonly SitePriceRepository $sitePrices,
    ) {}

    /** @param array<string, mixed> $product raw default-language product row */
    public function calculate(array $product, PriceContext $context): PriceResult
    {
        $own = $this->sitePrices->find((int)$product['uid'], $context->site) ?? $product;
        $base = new Amount((string)($own['price'] ?? '0'));
        $result = new PriceResult($base, $base, 'base', $context->quantity, (int)$product['uid']);

        $special = $own['special_price'] ?? null;
        if ($special !== null && $special !== '' && self::specialActive($product, $context)) {
            $special = new Amount((string)$special);
            if ($special->isLessThan($result->unitPrice)) {
                $result = $result->with($special, 'special');
            }
        }

        foreach ($this->findTierPrices((int)$product['uid'], $context) as $tier) {
            $price = $tier['value_type'] === 'discount'
                ? $base->percentOff((string)$tier['value'])
                : new Amount((string)$tier['value']);
            if ($price->isLessThan($result->unitPrice)) {
                $result = $result->with($price, 'tier');
            }
        }

        $rule = $this->catalogRules->bestPrice($product, $context, $base);
        if ($rule !== null && $rule['price']->isLessThan($result->unitPrice)) {
            $result = $result->with($rule['price'], 'rule');
        }

        $event = $this->eventDispatcher->dispatch(new ModifyCalculatedPriceEvent($product, $context, $result));
        return $event->getResult();
    }

    /**
     * Special price period (Magento special_from/to_date): from inclusive, to exclusive, 0 = open. The dates are on the
     * product and also govern a store's special price.
     */
    public static function specialActive(array $product, PriceContext $context): bool
    {
        $now = ($context->date ?? new \DateTimeImmutable())->getTimestamp();
        $from = (int)($product['special_from'] ?? 0);
        $to = (int)($product['special_to'] ?? 0);
        return ($from === 0 || $from <= $now) && ($to === 0 || $now < $to);
    }

    /**
     * Loads the tier prices of these products in one query (a product page prices all its variants, several times).
     * Only until resetTierPrices(): the caller scopes it, so long-running processes never price with old rows.
     *
     * @param list<int> $products
     */
    public function primeTierPrices(array $products): void
    {
        $products = array_values(array_unique(array_filter($products)));
        if ($products === []) {
            return;
        }
        foreach ($products as $product) {
            $this->tiers[$product] = [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TIER_TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('product', 'site', 'customer_group', 'min_qty', 'value', 'value_type')
            ->from(self::TIER_TABLE)
            ->where($qb->expr()->in('product', $qb->createNamedParameter($products, ArrayParameterType::INTEGER)))
            ->executeQuery()->fetchAllAssociative();
        foreach ($rows as $row) {
            $this->tiers[(int)$row['product']][] = $row;
        }
    }

    public function resetTierPrices(): void
    {
        $this->tiers = [];
    }

    /** @return list<array{value: string, value_type: string}> */
    private function findTierPrices(int $product, PriceContext $context): array
    {
        if (array_key_exists($product, $this->tiers)) {
            // the conditions of the query below
            $groups = [0, ...$context->customerGroups];
            return array_values(array_map(
                static fn(array $row) => ['value' => (string)$row['value'], 'value_type' => (string)$row['value_type']],
                array_filter($this->tiers[$product], static fn(array $row) => in_array((string)$row['site'], ['', $context->site], true)
                    && in_array((int)$row['customer_group'], $groups, true)
                    && bccomp((string)$row['min_qty'], (string)$context->quantity, 4) <= 0),
            ));
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TIER_TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return $qb->select('value', 'value_type')
            ->from(self::TIER_TABLE)
            ->where(
                $qb->expr()->in('site', $qb->createNamedParameter(array_values(array_unique(['', $context->site])), ArrayParameterType::STRING)),
                $qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->in('customer_group', $qb->createNamedParameter([0, ...$context->customerGroups], ArrayParameterType::INTEGER)),
                // decimal comparison in SQL: min_qty is decimal(12,4), the quantity is bound as a string
                $qb->expr()->lte('min_qty', $qb->createNamedParameter($context->quantity)),
            )
            ->executeQuery()
            ->fetchAllAssociative();
    }
}

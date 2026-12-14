<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspect;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Pricing\PriceCalculator;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * Bundle products (Magento "bundle"): options with selections; the customer picks per option.
 *
 * - select / radio: exactly one selection (none for an optional option), checkbox / multi: any number.
 * - Quantity per selection: its default quantity, or the customer's (1–999) when "customer may change quantity".
 * - Selections are products with their own price (simple – also a variant of a configurable product –, virtual,
 *   downloadable without extra links).
 *
 * Price per bundle:
 * - dynamic: sum of the chosen products' own prices (special, tier, catalog rules – each at its total quantity)
 *   × their quantities; every part is taxed with its own tax class (the cart shows the parts as lines);
 * - fixed: the bundle's own price (special/tier/rules apply) plus the surcharges of the chosen selections (fixed
 *   amount, or percent of that price) × their quantities; taxed as the bundle.
 *
 * The normalized choice ['<option uid>' => [['s' => selection uid, 'q' => quantity], …]] is what the cart stores.
 */
final class BundleResolver
{
    public const OPTION_KEY = '_bundle';
    private const MAX_QTY = 999;

    /** @var array<int, list<array<string, mixed>>> */
    private array $cache = [];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly CatalogRepository $catalog,
        private readonly PriceCalculator $priceCalculator,
        private readonly Context $context,
    ) {}

    /**
     * Options of a bundle with their selections (only products that can be sold here), titles in the current language.
     *
     * @return list<array{uid: int, title: string, input_type: string, is_required: bool, selections: list<array{uid: int, product: array<string, mixed>, default_qty: int, can_change_qty: bool, is_default: bool, price: string, price_type: string}>}>
     */
    public function options(int $bundle): array
    {
        if (isset($this->cache[$bundle])) {
            return $this->cache[$bundle];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_wscommerce_domain_model_bundleoption');
        $options = $qb->select('*')->from('tx_wscommerce_domain_model_bundleoption')
            ->where(
                $qb->expr()->eq('product', $qb->createNamedParameter($bundle, Connection::PARAM_INT)),
                $qb->expr()->in('sys_language_uid', [0, -1]),
            )
            ->orderBy('sorting')->addOrderBy('uid')
            ->executeQuery()->fetchAllAssociative();
        if ($options === []) {
            return $this->cache[$bundle] = [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_wscommerce_domain_model_bundleselection');
        $selections = $qb->select('*')->from('tx_wscommerce_domain_model_bundleselection')
            ->where($qb->expr()->in('bundle_option', $qb->createNamedParameter(array_map(static fn(array $o) => (int)$o['uid'], $options), \Doctrine\DBAL\ArrayParameterType::INTEGER)))
            ->orderBy('sorting')->addOrderBy('uid')
            ->executeQuery()->fetchAllAssociative();
        $products = array_column($this->catalog->findByUids(array_values(array_unique(array_map(static fn(array $s) => (int)$s['selection_product'], $selections))), true), null, 'uid');
        $overlay = $this->overlay();
        $result = [];
        foreach ($options as $option) {
            $title = (string)($overlay !== null ? ($overlay($option)['title'] ?? $option['title']) : $option['title']);
            $list = [];
            foreach ($selections as $selection) {
                $product = $products[(int)$selection['selection_product']] ?? null;
                if ((int)$selection['bundle_option'] !== (int)$option['uid'] || $product === null || !in_array((string)$product['product_type'], ['simple', 'virtual', 'downloadable'], true)) {
                    continue;
                }
                $list[] = [
                    'uid' => (int)$selection['uid'],
                    'product' => $product,
                    'default_qty' => max(1, (int)round((float)$selection['default_qty'])),
                    'can_change_qty' => (bool)$selection['can_change_qty'],
                    'is_default' => (bool)$selection['is_default'],
                    'price' => bcadd((string)$selection['price'], '0', 4),
                    'price_type' => (string)$selection['price_type'] === 'percent' ? 'percent' : 'fixed',
                ];
            }
            $result[] = [
                'uid' => (int)$option['uid'],
                'title' => $title,
                'input_type' => in_array($option['input_type'], ['select', 'radio', 'checkbox', 'multi'], true) ? (string)$option['input_type'] : 'select',
                'is_required' => (bool)$option['is_required'],
                'selections' => $list,
            ];
        }
        return $this->cache[$bundle] = $result;
    }

    /**
     * The customer's choice checked against the options; quantities fixed where the customer may not change them.
     *
     * @param array<int|string, mixed> $chosen option uid => selection uid | list of selection uids
     * @param array<int|string, mixed> $quantities selection uid => quantity (only where allowed)
     * @return array<string, list<array{s: int, q: int}>>
     * @throws CartException bundle_option_required (option title) | not_purchasable
     */
    public function normalize(array $bundleRow, array $chosen, array $quantities = []): array
    {
        $options = $this->options((int)$bundleRow['uid']);
        if ($options === []) {
            throw new CartException('not_purchasable', [(string)$bundleRow['title']]);
        }
        $result = [];
        foreach ($options as $option) {
            $picked = $chosen[$option['uid']] ?? $chosen[(string)$option['uid']] ?? [];
            $picked = array_values(array_unique(array_filter(array_map('intval', array_filter((array)$picked, 'is_scalar')), static fn(int $v) => $v > 0)));
            $multiple = in_array($option['input_type'], ['checkbox', 'multi'], true);
            if (!$multiple && count($picked) > 1) {
                $picked = array_slice($picked, 0, 1);
            }
            $lines = [];
            foreach ($option['selections'] as $selection) {
                if (!in_array($selection['uid'], $picked, true)) {
                    continue;
                }
                $quantity = $selection['default_qty'];
                $wanted = $quantities[$selection['uid']] ?? $quantities[(string)$selection['uid']] ?? null;
                if ($selection['can_change_qty'] && is_numeric($wanted)) {
                    $quantity = max(1, min(self::MAX_QTY, (int)$wanted));
                }
                $lines[] = ['s' => $selection['uid'], 'q' => $quantity];
            }
            if (count($lines) !== count($picked)) {
                // a selection that does not belong to the option (or is no longer sold)
                throw new CartException('bundle_option_required', [$option['title']]);
            }
            if ($lines === [] && $option['is_required']) {
                throw new CartException('bundle_option_required', [$option['title']]);
            }
            if ($lines !== []) {
                $result[(string)$option['uid']] = $lines;
            }
        }
        if ($result === []) {
            throw new CartException('bundle_option_required', [(string)$bundleRow['title']]);
        }
        return $result;
    }

    /**
     * The chosen parts in option order.
     *
     * @param array<string, list<array{s: int, q: int}>> $normalized
     * @return list<array{option: string, selection: array<string, mixed>, product: array<string, mixed>, qty: int}>
     */
    public function parts(int $bundle, array $normalized): array
    {
        $parts = [];
        foreach ($this->options($bundle) as $option) {
            foreach ($normalized[(string)$option['uid']] ?? [] as $line) {
                foreach ($option['selections'] as $selection) {
                    if ($selection['uid'] === (int)$line['s']) {
                        $parts[] = ['option' => $option['title'], 'selection' => $selection, 'product' => $selection['product'], 'qty' => max(1, (int)$line['q'])];
                    }
                }
            }
        }
        return $parts;
    }

    /**
     * Price of one bundle and of each part (dynamic: the part's unit price; fixed: the surcharge per piece).
     *
     * @param list<array{option: string, selection: array<string, mixed>, product: array<string, mixed>, qty: int}> $parts
     * @return array{unit: Amount, regular: Amount, parts: list<Amount>}
     */
    public function price(array $bundleRow, array $parts, PriceContext $context, int $bundles = 1): array
    {
        $unit = Amount::zero();
        $regular = Amount::zero();
        $partPrices = [];
        if ((string)($bundleRow['price_type'] ?? 'dynamic') === 'fixed') {
            $base = $this->priceCalculator->calculate($bundleRow, $context->withQuantity($bundles));
            $unit = $base->unitPrice;
            $regular = $base->regularPrice;
            foreach ($parts as $part) {
                $surcharge = $this->surcharge($part['selection'], $base->unitPrice);
                $partPrices[] = $surcharge;
                $unit = $unit->add($surcharge->multiply($part['qty']));
                $regular = $regular->add($this->surcharge($part['selection'], $base->regularPrice)->multiply($part['qty']));
            }
        } else {
            foreach ($parts as $part) {
                $price = $this->priceCalculator->calculate($part['product'], $context->withQuantity($part['qty'] * $bundles));
                $partPrices[] = $price->unitPrice;
                $unit = $unit->add(new Amount(bcmul($price->unitPrice->toDecimalString(2), (string)$part['qty'], 2)));
                $regular = $regular->add(new Amount(bcmul($price->regularPrice->toDecimalString(2), (string)$part['qty'], 2)));
            }
        }
        return ['unit' => new Amount($unit->toDecimalString(2)), 'regular' => new Amount($regular->toDecimalString(2)), 'parts' => $partPrices];
    }

    /**
     * "from" price: the cheapest choice of every required option (default quantities); without required options the
     * cheapest single selection.
     *
     * @return array{unit: Amount, regular: Amount}|null
     */
    public function lowestPrice(array $bundleRow, PriceContext $context): ?array
    {
        $options = array_values(array_filter($this->options((int)$bundleRow['uid']), static fn(array $o) => $o['selections'] !== []));
        if ($options === []) {
            return null;
        }
        $required = array_values(array_filter($options, static fn(array $o) => $o['is_required']));
        $cheapest = function (array $option) use ($bundleRow, $context): array {
            $best = null;
            foreach ($option['selections'] as $selection) {
                $part = ['option' => $option['title'], 'selection' => $selection, 'product' => $selection['product'], 'qty' => $selection['default_qty']];
                $price = $this->price($bundleRow, [$part], $context);
                if ($best === null || $price['unit']->isLessThan($best[1]['unit'])) {
                    $best = [$part, $price];
                }
            }
            return $best[0];
        };
        if ($required !== []) {
            $parts = array_map($cheapest, $required);
        } else {
            $candidates = array_map($cheapest, $options);
            usort($candidates, fn(array $a, array $b) => $this->price($bundleRow, [$a], $context)['unit']->compare($this->price($bundleRow, [$b], $context)['unit']));
            $parts = [$candidates[0]];
        }
        $price = $this->price($bundleRow, $parts, $context);
        return ['unit' => $price['unit'], 'regular' => $price['regular']];
    }

    /** Forget the loaded options (long-running processes after a change of products or stock). */
    public function reset(): void
    {
        $this->cache = [];
    }

    private function surcharge(array $selection, Amount $base): Amount
    {
        return $selection['price_type'] === 'percent'
            ? new Amount(bcdiv(bcmul($base->toDecimalString(2), $selection['price'], 6), '100', 2))
            : new Amount(bcadd($selection['price'], '0', 2));
    }

    /** Title overlay of the options in the current language, null in the default language. */
    private function overlay(): ?\Closure
    {
        $language = $this->context->getAspect('language');
        if (!$language instanceof LanguageAspect || $language->getContentId() === 0) {
            return null;
        }
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $this->context);
        return static fn(array $row): array => $pageRepository->getLanguageOverlay('tx_wscommerce_domain_model_bundleoption', $row, $language) ?? $row;
    }
}

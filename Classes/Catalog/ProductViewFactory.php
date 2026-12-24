<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Resource\FileReference;
use TYPO3\CMS\Core\Resource\FileRepository;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use WapplerSystems\Commerce\Attribute\AttributeSetRepository;
use WapplerSystems\Commerce\Catalog\View\AttributeGroupView;
use WapplerSystems\Commerce\Catalog\View\OptionView;
use WapplerSystems\Commerce\Catalog\View\ProductCard;
use WapplerSystems\Commerce\Catalog\View\ProductDetail;
use WapplerSystems\Commerce\Catalog\View\VariantView;
use WapplerSystems\Commerce\Pricing\DisplayPrice;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Product\CustomOptionRepository;
use WapplerSystems\Commerce\Product\DownloadableLinkRepository;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\ProductType\Exception\NotPriceableException;
use WapplerSystems\Commerce\ProductType\Exception\SelectionRequiredException;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Overlaid product rows (CatalogRepository) → view objects for listing and detail page.
 * Prices always come from the default-language row ("uid"): prices are l10n_mode=exclude.
 */
final class ProductViewFactory
{
    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly ValueRepository $values,
        private readonly AttributeSetRepository $sets,
        private readonly AttributePresenter $presenter,
        private readonly ProductTypeRegistry $types,
        private readonly FileRepository $files,
        private readonly Context $context,
        private readonly LoggerInterface $logger,
        private readonly CustomOptionRepository $customOptions,
        private readonly DownloadableLinkRepository $downloadLinks,
        private readonly \WapplerSystems\Commerce\Pricing\SitePriceRepository $sitePrices,
        private readonly \WapplerSystems\Commerce\Cart\BundleResolver $bundles,
        private readonly \WapplerSystems\Commerce\Pricing\PriceIndex\PriceIndexRepository $priceIndex,
        private readonly \WapplerSystems\Commerce\Product\ProductImages $productImages,
        private readonly \Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher,
        private readonly \WapplerSystems\Commerce\Pricing\PriceCalculator $priceCalculator,
        private readonly \WapplerSystems\Commerce\Promotion\ProductFactsProvider $facts,
    ) {}

    /** @var array<int, FileReference|null> product uid => first image of the listing being built */
    private array $cardImages = [];

    /**
     * Options of a bundle for the detail page: per selection its price label (dynamic: the product's price; fixed:
     * the surcharge) and availability. A required option without an available selection makes the bundle unbuyable.
     *
     * @return list<array{uid: int, title: string, input_type: string, is_required: bool, selections: list<array<string, mixed>>}>
     */
    private function bundleOptions(array $row, PriceContext $priceContext): array
    {
        $fixed = (string)($row['price_type'] ?? 'dynamic') === 'fixed';
        $result = [];
        foreach ($this->bundles->options((int)$row['uid']) as $option) {
            $selections = [];
            foreach ($option['selections'] as $selection) {
                $product = $selection['product'];
                $type = (string)$product['product_type'];
                $price = $this->bundles->price($row, [['option' => $option['title'], 'selection' => $selection, 'product' => $product, 'qty' => 1]], $priceContext);
                $selections[] = [
                    'uid' => $selection['uid'],
                    'title' => (string)$product['title'],
                    'sku' => (string)$product['sku'],
                    'defaultQty' => $selection['default_qty'],
                    'canChangeQty' => $selection['can_change_qty'],
                    'isDefault' => $selection['is_default'],
                    'inStock' => !$this->types->has($type) || !$this->types->get($type)->hasOwnStock() || self::available($product),
                    // dynamic: price of one piece; fixed: surcharge of one piece (0 = included)
                    'price' => $fixed ? $price['parts'][0]->toDecimalString(2) : $price['unit']->toDecimalString(2),
                    'surcharge' => $fixed,
                ];
            }
            $result[] = ['uid' => $option['uid'], 'title' => $option['title'], 'input_type' => $option['input_type'], 'is_required' => $option['is_required'], 'selections' => $selections];
        }
        return $result;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<ProductCard>
     */
    public function cards(array $rows, PriceContext $priceContext, bool $live = false): array
    {
        $uids = array_map(static fn(array $row) => (int)$row['uid'], $rows);
        if ($live) {
            // store prices of the whole listing in one query
            $this->sitePrices->prime($uids, $priceContext->site);
        } else {
            // the price index answers for the whole listing in one query; products without a row are priced live
            $this->priceIndex->prime($uids, $priceContext->site, $priceContext->customerGroups, (int)$this->context->getPropertyFromAspect('date', 'timestamp'));
        }
        $this->cardImages = $this->productImages->first($rows);
        try {
            return array_map(fn(array $row) => $this->card($row, $priceContext, $live), $rows);
        } finally {
            $this->cardImages = [];
        }
    }

    public function detail(array $row, PriceContext $priceContext, SiteLanguage $language): ProductDetail
    {
        try {
            return $this->buildDetail($row, $priceContext, $language);
        } finally {
            $this->priceCalculator->resetTierPrices();
        }
    }

    private function buildDetail(array $row, PriceContext $priceContext, SiteLanguage $language): ProductDetail
    {
        $uid = (int)$row['uid'];
        $set = (int)$row['attribute_set'];
        $values = $this->values->findForProduct($uid, $this->languageId());

        $groups = [];
        foreach ($this->sets->getGroups($set) as $group) {
            $attributes = array_values(array_filter($group['attributes'], fn(int $a) => !$this->presenter->isVariantAxis($a) || $row['product_type'] !== 'configurable'));
            $presented = $this->presenter->present($values, $attributes, $language);
            if ($presented !== []) {
                $groups[] = new AttributeGroupView($group['title'], $presented);
            }
        }

        $axes = [];
        $variants = [];
        if ($row['product_type'] === 'configurable') {
            $variantRows = $this->catalog->findVariants($uid);
            // every variant is priced (variant table, from price): their prices and rule facts in a few queries
            $variantUids = array_map(static fn(array $v) => (int)$v['uid'], $variantRows);
            $this->sitePrices->prime([$uid, ...$variantUids], $priceContext->site);
            $this->priceCalculator->primeTierPrices([$uid, ...$variantUids]);
            $this->facts->primeVariants($row, $variantRows);
            $variantValues = $this->values->findForProducts(array_map(static fn(array $v) => (int)$v['uid'], $variantRows), $this->languageId());
            // only axes the variants actually use: a set may offer colour and size, a product vary in size only
            $axisUids = array_values(array_filter(
                $this->axes($set),
                static fn(int $axis) => array_filter($variantValues, static fn(array $v) => ($v[$axis] ?? null) !== null && ($v[$axis] ?? null) !== []) !== []
            ));
            foreach ($axisUids as $axis) {
                $axes[] = ['uid' => $axis, 'label' => $this->presenter->label($axis)];
            }
            // images of every variant in two queries (colour variants show their own gallery)
            $variantImages = $this->productImages->all($variantRows);
            foreach ($variantRows as $variant) {
                $axisValues = [];
                foreach ($axisUids as $axis) {
                    $view = $this->presenter->presentOne($axis, $variantValues[(int)$variant['uid']][$axis] ?? null, $language);
                    if ($view !== null) {
                        $axisValues[$axis] = $view;
                    }
                }
                $variants[] = new VariantView(
                    (int)$variant['uid'],
                    (string)$variant['sku'],
                    (string)$variant['title'],
                    $axisValues,
                    $this->displayPrice($variant, $priceContext, (bool)($row['request_only'] ?? false)),
                    self::available($variant),
                    implode(', ', array_map(static fn($v) => $v->text, $axisValues)),
                    (int)$variant['stock'] <= 0 && (bool)($variant['backorders'] ?? false) && \WapplerSystems\Commerce\Inventory\StockRepository::isManaged($variant),
                    $variantImages[(int)$variant['uid']][0] ?? null,
                    array_values(array_merge(...array_map(static fn($v) => array_map(static fn($o) => $o->uid, $v->options), array_values($axisValues)))),
                    $variantImages[(int)$variant['uid']] ?? [],
                    \WapplerSystems\Commerce\Inventory\StockRepository::isManaged($variant),
                );
            }
            // the options of each axis for the swatches of the variant choice, in the order of the option list
            $axes = $this->axisOptions($axes, $variants);
        }

        $card = $this->card($row, $priceContext);
        $parts = $row['product_type'] === 'grouped' ? $this->cards($this->catalog->findLinked($uid, 'grouped'), $priceContext) : [];
        $type = (string)$row['product_type'];
        $bundleOptions = $type === 'bundle' ? $this->bundleOptions($row, $priceContext) : [];
        $purchasable = match ($type) {
            'configurable' => array_filter($variants, static fn(VariantView $v) => $v->inStock) !== [],
            'grouped' => $parts !== [],
            'bundle' => $bundleOptions !== [] && array_filter($bundleOptions, static fn(array $o) => $o['is_required']
                && array_filter($o['selections'], static fn(array $s) => $s['inStock']) === []) === [],
            default => $this->types->has($type) && $this->types->get($type)->isDirectlyPurchasable() && $card->inStock,
        };

        $customOptions = in_array($type, ['grouped', 'bundle'], true) ? [] : $this->customOptions->findForProduct($uid);
        // file uploads are not supported in the cart yet: a required file option blocks the purchase
        foreach ($customOptions as $option) {
            if ($option['input_type'] === 'file' && (bool)$option['is_required']) {
                $purchasable = false;
            }
        }

        return new ProductDetail(
            $card,
            $this->images($row),
            $groups,
            $axes,
            $variants,
            $parts,
            [
                'related' => $this->cards($this->catalog->findLinked($uid, 'related'), $priceContext),
                'upsell' => $this->cards($this->catalog->findLinked($uid, 'upsell'), $priceContext),
                'crosssell' => $this->cards($this->catalog->findLinked($uid, 'crosssell'), $priceContext),
            ],
            $customOptions,
            $purchasable,
            $type === 'downloadable' ? $this->downloadLinkViews($uid) : [],
            \WapplerSystems\Commerce\Cart\SaleQuantity::limits($row),
            $bundleOptions,
            $type === 'bundle' ? ((string)($row['price_type'] ?? 'dynamic') === 'fixed' ? 'fixed' : 'dynamic') : '',
            $type === 'bundle' ? $this->bundles->price($row, [], $priceContext)['unit']->toDecimalString(2) : '0.00',
        );
    }

    private function sampleUrl(int $link): ?string
    {
        $site = ($GLOBALS['TYPO3_REQUEST'] ?? null)?->getAttribute('site');
        return $site instanceof \TYPO3\CMS\Core\Site\Entity\Site
            ? rtrim($site->getBase()->getPath(), '/') . '/' . \WapplerSystems\Commerce\Download\DownloadService::PATH . \WapplerSystems\Commerce\Download\DownloadMiddleware::SAMPLE . $link
            : null;
    }

    /** @return list<array<string, mixed>> links with the URL of their sample (if they have one) */
    private function downloadLinkViews(int $product): array
    {
        $links = [];
        foreach ($this->downloadLinks->findForProduct($product) as $link) {
            $sample = $this->downloadLinks->sample((int)$link['uid']);
            // public storage: the file URL; protected storage: through the download middleware (samples only)
            $link['sampleUrl'] = match (true) {
                $sample === null => null,
                $sample->getOriginalFile()->getStorage()->isPublic() => $sample->getPublicUrl(),
                default => $this->sampleUrl((int)$link['uid']),
            };
            $links[] = $link;
        }
        return $links;
    }

    /**
     * Adds to each axis its options that the variants use, sorted like the attribute's option list.
     *
     * @param list<array{uid: int, label: string}> $axes
     * @param list<VariantView> $variants
     * @return list<array{uid: int, label: string, options: list<\WapplerSystems\Commerce\Catalog\View\OptionView>, swatches: bool}>
     */
    private function axisOptions(array $axes, array $variants): array
    {
        $options = [];
        foreach ($variants as $variant) {
            foreach ($variant->axisValues as $axis => $value) {
                foreach ($value->options as $option) {
                    $options[$axis][$option->uid] = $option;
                }
            }
        }
        $uids = array_merge([], ...array_map('array_keys', array_values($options)));
        $sorting = [];
        if ($uids !== []) {
            $qb = \TYPO3\CMS\Core\Utility\GeneralUtility::makeInstance(\TYPO3\CMS\Core\Database\ConnectionPool::class)
                ->getQueryBuilderForTable('tx_wscommerce_domain_model_attributeoption');
            $qb->getRestrictions()->removeAll();
            // options may come translated: sort by the default-language record
            foreach ($qb->select('uid', 'l10n_parent', 'sorting')->from('tx_wscommerce_domain_model_attributeoption')
                ->where($qb->expr()->in('uid', $qb->createNamedParameter($uids, \Doctrine\DBAL\ArrayParameterType::INTEGER)))
                ->executeQuery()->fetchAllAssociative() as $row) {
                $sorting[(int)$row['uid']] = (int)$row['sorting'];
            }
        }
        foreach ($axes as $i => $axis) {
            $list = array_values($options[$axis['uid']] ?? []);
            usort($list, static fn($a, $b) => ($sorting[$a->uid] ?? 0) <=> ($sorting[$b->uid] ?? 0));
            $axes[$i]['options'] = $list;
            $axes[$i]['swatches'] = $list !== [] && array_filter($list, static fn($o) => (string)$o->swatch !== '') === $list;
        }
        return $axes;
    }

    /** First image of a product (the translation's own images win). */
    public function image(array $row): ?FileReference
    {
        return $this->images($row)[0] ?? null;
    }

    /**
     * Axis values of a variant ("Farbe: Rot, Größe: S"), in set order.
     *
     * @return list<\WapplerSystems\Commerce\Catalog\View\AttributeView>
     */
    public function variantValues(array $parent, array $variant, SiteLanguage $language): array
    {
        return $this->presenter->present(
            $this->values->findForProduct((int)$variant['uid'], $this->languageId()),
            $this->axes((int)$parent['attribute_set']),
            $language
        );
    }

    /** @param array<string, mixed> $row */
    private function card(array $row, PriceContext $priceContext, bool $live = true): ProductCard
    {
        $type = (string)$row['product_type'];
        $swatches = [];
        $variantCount = 0;
        $inStock = self::available($row);
        $backorder = $inStock && (int)$row['stock'] <= 0 && \WapplerSystems\Commerce\Inventory\StockRepository::isManaged($row);
        $indexed = $live ? null : $this->priceIndex->find((int)$row['uid']);
        $price = null;
        if ($indexed !== null) {
            // what the price index computed for this store and customer group (no variant queries, no pricing)
            $variantCount = (int)$indexed['variant_count'];
            $inStock = (bool)$indexed['in_stock'];
            $backorder = (bool)$indexed['backorder'];
            foreach (array_filter(explode(',', (string)$indexed['swatches'])) as $option) {
                $view = $this->presenter->option((int)$option);
                if ($view?->swatch !== null) {
                    $swatches[] = $view;
                }
            }
            $price = (int)$indexed['has_price'] === 1
                ? new DisplayPrice(new \WapplerSystems\Commerce\Pricing\Amount((string)$indexed['price']), new \WapplerSystems\Commerce\Pricing\Amount((string)$indexed['regular']), (bool)$indexed['is_from'])
                : null;
        } elseif ($type === 'configurable') {
            $variants = $this->catalog->findVariants((int)$row['uid']);
            $variantCount = count($variants);
            $inStock = array_filter($variants, self::available(...)) !== [];
            // only variants on backorder are left
            $backorder = $inStock && array_filter($variants, static fn(array $v) => (int)$v['stock'] > 0 || !\WapplerSystems\Commerce\Inventory\StockRepository::isManaged($v)) === [];
            // variants that keep no stock (licences): no stock line on the card
            $managedVariants = array_filter($variants, \WapplerSystems\Commerce\Inventory\StockRepository::isManaged(...)) !== [];
            $swatches = $this->swatches((int)$row['attribute_set'], $variants);
        } elseif (!$this->types->has($type) || !$this->types->get($type)->hasOwnStock()) {
            // grouped/bundle: availability is decided per part
            $inStock = true;
            $backorder = false;
        }
        $images = array_key_exists((int)$row['uid'], $this->cardImages) ? array_filter([$this->cardImages[(int)$row['uid']]]) : $this->images($row);
        $tracksStock = $type === 'configurable'
            ? ($managedVariants ?? true)
            : ($this->types->has($type) && $this->types->get($type)->hasOwnStock() && \WapplerSystems\Commerce\Inventory\StockRepository::isManaged($row));
        if ($indexed === null) {
            $price = $this->displayPrice($row, $priceContext);
        }
        $msrp = $row['msrp'] ?? null;
        $msrp = $msrp !== null && $price !== null && bccomp((string)$msrp, $price->price, 2) > 0 ? bcadd((string)$msrp, '0', 2) : '';
        return new ProductCard(
            (int)$row['uid'],
            $type,
            (string)$row['title'],
            (string)$row['sku'],
            $images[0] ?? null,
            $price,
            $inStock,
            $swatches,
            $variantCount,
            isset($row['_link_qty']) ? rtrim(rtrim((string)$row['_link_qty'], '0'), '.') : '1',
            $tracksStock,
            $backorder,
            (float)($row['rating_average'] ?? 0),
            (int)($row['rating_count'] ?? 0),
            (bool)($row['request_only'] ?? false),
            (string)($row['short_description'] ?? ''),
            (string)($row['description'] ?? ''),
            $msrp,
        );
    }

    /** null = "price on request": no price (request-only product or variant of one) or not priceable */
    private function displayPrice(array $row, PriceContext $priceContext, bool $onRequest = false): ?DisplayPrice
    {
        if ($onRequest || (bool)($row['request_only'] ?? false)) {
            return null;
        }
        $type = (string)$row['product_type'];
        if (!$this->types->has($type)) {
            $this->logger->warning('Unknown product type "{type}" on product {uid}', ['type' => $type, 'uid' => $row['uid']]);
            return null;
        }
        try {
            $price = $this->types->get($type)->calculateDisplayPrice($row, $priceContext);
            return $this->eventDispatcher->dispatch(new \WapplerSystems\Commerce\Pricing\Event\ModifyDisplayPriceEvent($row, $priceContext, $price))->getDisplayPrice();
        } catch (NotPriceableException|SelectionRequiredException $e) {
            $this->logger->warning('No display price for product {uid}: {message}', ['uid' => $row['uid'], 'message' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Options with a swatch colour of the variant axes that the available variants actually use.
     *
     * @param list<array<string, mixed>> $variants
     * @return list<OptionView>
     */
    private function swatches(int $set, array $variants): array
    {
        if ($variants === []) {
            return [];
        }
        $values = $this->values->findForProducts(array_map(static fn(array $v) => (int)$v['uid'], $variants), $this->languageId());
        $swatches = [];
        foreach ($this->axes($set) as $axis) {
            foreach ($values as $productValues) {
                foreach ((array)($productValues[$axis] ?? []) as $optionUid) {
                    $option = $this->presenter->option((int)$optionUid);
                    if ($option?->swatch !== null) {
                        $swatches[$option->uid] = $option;
                    }
                }
            }
        }
        return array_values($swatches);
    }

    /** @return list<int> variant axes of a set, in set order */
    private function axes(int $set): array
    {
        return array_values(array_filter($this->sets->getAttributeUids($set), $this->presenter->isVariantAxis(...)));
    }

    /** @return list<FileReference> */
    private function images(array $row): array
    {
        // images are translatable: the translation's own images win, an untranslated image field falls back
        $images = [];
        foreach (array_unique([(int)($row['_LOCALIZED_UID'] ?? 0), (int)$row['uid']]) as $uid) {
            if ($uid > 0 && $images === []) {
                $images = array_values(array_filter(
                    $this->files->findByRelation(ProductRowRepository::TABLE, 'images', $uid),
                    static fn($file) => $file instanceof FileReference
                ));
            }
        }
        return $images;
    }

    private function languageId(): int
    {
        return (int)$this->context->getPropertyFromAspect('language', 'contentId', 0);
    }

    /** In stock, or out of stock with backorders allowed: can be bought. */
    private static function available(array $row): bool
    {
        return (int)$row['stock'] > 0 || (bool)($row['backorders'] ?? false) || !\WapplerSystems\Commerce\Inventory\StockRepository::isManaged($row);
    }
}

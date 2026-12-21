<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Feed;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspectFactory;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendRestrictionContainer;
use TYPO3\CMS\Core\Resource\FileReference;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Catalog\AttributePresenter;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Catalog\View\VariantView;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Feed\Event\ModifyProductFeedItemEvent;
use WapplerSystems\Commerce\Pricing\DisplayPrice;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Product\Visibility;
use WapplerSystems\Commerce\Store\StoreScope;
use WapplerSystems\Commerce\Store\StoreSettings;
use WapplerSystems\Commerce\Tax\TaxRateRepository;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * The items of the product feed (Google Merchant Center attributes, also read by idealo, billiger.de and most price
 * comparison sites): one item per product a guest can buy on its own – per variant for configurable products (with
 * item_group_id), simple, virtual and downloadable products and bundles with a fixed price. Left out: grouped products
 * and bundles priced "from", products on request, without price or without a page of their own.
 *
 * Prices are what a guest pays, including tax (in net-price shops the tax of the shop's origin country is added – price
 * portals and Google show consumer prices); a reduced price goes into sale_price. Brand, GTIN and MPN come from the
 * attributes with the codes in BRAND_CODES, GTIN_CODES and MPN_CODES. ModifyProductFeedItemEvent changes or drops items.
 */
final class ProductFeedBuilder
{
    public const BRAND_CODES = ['brand', 'manufacturer'];
    public const GTIN_CODES = ['gtin', 'ean', 'gtin13', 'upc', 'isbn'];
    public const MPN_CODES = ['mpn', 'manufacturer_sku'];
    private const CHUNK = 100;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly CatalogRepository $catalog,
        private readonly ProductViewFactory $views,
        private readonly ValueRepository $values,
        private readonly AttributeDefinitionRepository $attributes,
        private readonly AttributePresenter $presenter,
        private readonly TaxRateRepository $taxRates,
        private readonly Context $context,
        private readonly EventDispatcherInterface $events,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return \Generator<int, array<string, string|list<string>>> items in product order */
    public function items(Site $site, SiteLanguage $language): \Generator
    {
        $this->context->setAspect('language', LanguageAspectFactory::createFromSiteLanguage($language));
        $settings = CheckoutSettings::fromSite($site, $language->getLanguageId());
        $store = StoreSettings::of($site, $language->getLanguageId());
        $detailPid = (int)$store->get('commerce.detailPid', 0);
        if ($detailPid <= 0) {
            return;
        }
        $priceContext = new PriceContext([], '1', $this->context->getPropertyFromAspect('date', 'full'), $site->getIdentifier());
        $categories = $this->categoryPaths($language->getLanguageId());
        $codes = [
            'brand' => $this->attributeUids(self::BRAND_CODES),
            'gtin' => $this->attributeUids(self::GTIN_CODES),
            'mpn' => $this->attributeUids(self::MPN_CODES),
        ];
        foreach (array_chunk($this->productUids($site, $language), self::CHUNK) as $uids) {
            foreach ($this->catalog->findByUids($uids) as $row) {
                try {
                    yield from $this->productItems($row, $site, $language, $settings, $priceContext, $detailPid, $categories, $codes);
                } catch (\Throwable $e) {
                    // one broken product must not take the whole feed down
                    $this->logger->warning('Product feed: product {uid} skipped: {message}', ['uid' => $row['uid'], 'message' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * @param array<int, string> $categories
     * @param array<string, list<int>> $codes
     * @return \Generator<int, array<string, string|list<string>>>
     */
    private function productItems(array $row, Site $site, SiteLanguage $language, CheckoutSettings $settings, PriceContext $priceContext, int $detailPid, array $categories, array $codes): \Generator
    {
        $type = (string)$row['product_type'];
        if ($type === 'grouped' || (bool)($row['request_only'] ?? false)) {
            return;
        }
        $detail = $this->views->detail($row, $priceContext, $language);
        $card = $detail->product;
        if ($card->onRequest) {
            return;
        }
        $uid = (int)$row['uid'];
        $link = (string)$site->getRouter()->generateUri($detailPid, [
            '_language' => $language,
            'tx_wscommerce_productdetail' => ['action' => 'show', 'controller' => 'Product', 'product' => $uid],
        ]);
        $base = (string)$site->getBase();
        $images = array_values(array_filter(array_map(static fn(FileReference $image) => self::absolute((string)$image->getPublicUrl(), $base), $detail->images)));
        $description = self::text($card->shortDescription !== '' ? $card->shortDescription : $card->description);
        $taxFactor = $this->taxFactor($row, $settings);
        $productType = $categories[$this->firstCategory($uid)] ?? '';

        $variantRows = $type === 'configurable' ? array_column($this->catalog->findVariants($uid), null, 'uid') : [];
        $values = $this->values->findForProducts([$uid, ...array_keys($variantRows)], $language->getLanguageId(), $site->getIdentifier());
        $own = fn(int $product, string $field): string => $this->attributeText($values[$product] ?? [], $codes[$field], $language);

        $common = array_filter([
            'description' => $description,
            'condition' => 'new',
            'brand' => $own($uid, 'brand'),
            'product_type' => $productType,
        ], static fn(string $value) => $value !== '');

        if ($type === 'configurable') {
            foreach ($detail->variants as $variant) {
                if ($variant->price === null) {
                    continue;
                }
                $variantRow = $variantRows[$variant->uid] ?? [];
                $variantImages = array_values(array_filter(array_map(static fn(FileReference $image) => self::absolute((string)$image->getPublicUrl(), $base), $variant->images)));
                $item = $this->item(
                    $variant->sku !== '' ? $variant->sku : 'P' . $variant->uid,
                    trim($card->title . ($variant->label !== '' ? ' – ' . $variant->label : '')),
                    $link,
                    $variantImages !== [] ? $variantImages : $images,
                    $variant->price,
                    self::availability($variant->inStock, $variant->backorder),
                    $taxFactor,
                    $settings->currency,
                    (float)($variantRow['weight'] ?? 0) ?: (float)($row['weight'] ?? 0),
                    $own($variant->uid, 'gtin'),
                    $own($variant->uid, 'mpn'),
                ) + ['item_group_id' => $card->sku !== '' ? $card->sku : 'P' . $uid] + $common;
                $item = $this->dispatch($item, $row, $variant, $site, $language);
                if ($item !== null) {
                    yield $item;
                }
            }
            return;
        }
        if ($card->price === null || $card->price->isFrom) {
            return;
        }
        $item = $this->item(
            $card->sku !== '' ? $card->sku : 'P' . $uid,
            $card->title,
            $link,
            $images,
            $card->price,
            self::availability(!$card->tracksStock || $card->inStock, $card->backorder),
            $taxFactor,
            $settings->currency,
            (float)($row['weight'] ?? 0),
            $own($uid, 'gtin'),
            $own($uid, 'mpn'),
        ) + $common;
        $item = $this->dispatch($item, $row, null, $site, $language);
        if ($item !== null) {
            yield $item;
        }
    }

    /**
     * @param list<string> $images
     * @return array<string, string|list<string>>
     */
    private function item(string $id, string $title, string $link, array $images, DisplayPrice $price, string $availability, string $taxFactor, string $currency, float $weight, string $gtin, string $mpn): array
    {
        $gross = static fn(string $amount): string => bcadd(bcmul($amount, $taxFactor, 6), '0.005', 2);
        $item = [
            'id' => mb_substr($id, 0, 50),
            'title' => mb_substr($title, 0, 150),
            'link' => $link,
            'availability' => $availability,
            'price' => $gross($price->regular->toDecimalString(4)) . ' ' . $currency,
        ];
        if ($price->isReduced) {
            $item['sale_price'] = $gross($price->amount->toDecimalString(4)) . ' ' . $currency;
        }
        if ($images !== []) {
            $item['image_link'] = $images[0];
            if (count($images) > 1) {
                $item['additional_image_link'] = array_slice($images, 1, 10);
            }
        }
        if ($gtin !== '') {
            $item['gtin'] = $gtin;
        }
        if ($mpn !== '') {
            $item['mpn'] = $mpn;
        }
        if ($gtin === '' && $mpn === '') {
            // Google: say so instead of leaving the identifiers out (own products, handmade, …)
            $item['identifier_exists'] = 'no';
        }
        if ($weight > 0) {
            $item['shipping_weight'] = rtrim(rtrim(number_format($weight, 3, '.', ''), '0'), '.') . ' kg';
        }
        return $item;
    }

    /** @return array<string, string|list<string>>|null */
    private function dispatch(array $item, array $row, ?VariantView $variant, Site $site, SiteLanguage $language): ?array
    {
        $event = $this->events->dispatch(new ModifyProductFeedItemEvent($item, $row, $variant, $site, $language));
        return $event->getItem();
    }

    /** Factor from the shown price to the consumer price: 1, or 1 + tax rate of the origin country in net-price shops. */
    private function taxFactor(array $row, CheckoutSettings $settings): string
    {
        if ($settings->pricesIncludeTax || $settings->originCountry === '') {
            return '1';
        }
        $rate = $this->taxRates->rate((string)($row['tax_class'] ?? 'standard'), $settings->originCountry, $settings->storagePids);
        return bcadd('1', bcdiv($rate, '100', 6), 6);
    }

    private static function availability(bool $inStock, bool $backorder): string
    {
        return match (true) {
            $backorder => 'backorder',
            $inStock => 'in_stock',
            default => 'out_of_stock',
        };
    }

    /**
     * Default-language uids of the products of the site with a page of their own, in catalog order; in another
     * language only those translated there (or "all languages") – like the XML sitemap.
     *
     * @return list<int>
     */
    private function productUids(Site $site, SiteLanguage $language): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(ProductRowRepository::TABLE);
        $qb->setRestrictions(new FrontendRestrictionContainer($this->context));
        $qb->select('uid', 'sys_language_uid')->from(ProductRowRepository::TABLE)
            ->where(
                $qb->expr()->in('sys_language_uid', [0, -1]),
                $qb->expr()->eq('parent', 0),
                $qb->expr()->neq('visibility', Visibility::NOT_INDIVIDUALLY),
                StoreScope::constraint($qb, $site->getIdentifier()),
            )
            ->orderBy('sorting')->addOrderBy('uid');
        $rows = $qb->executeQuery()->fetchAllAssociative();
        if ($language->getLanguageId() > 0 && $rows !== []) {
            $tq = $this->connectionPool->getQueryBuilderForTable(ProductRowRepository::TABLE);
            $tq->setRestrictions(new FrontendRestrictionContainer($this->context));
            $translated = array_flip(array_map('intval', $tq->select('l10n_parent')->from(ProductRowRepository::TABLE)
                ->where(
                    $tq->expr()->eq('sys_language_uid', $language->getLanguageId()),
                    $tq->expr()->in('l10n_parent', array_map(static fn(array $row) => (int)$row['uid'], $rows)),
                )
                ->executeQuery()->fetchFirstColumn()));
            $rows = array_filter($rows, static fn(array $row) => (int)$row['sys_language_uid'] === -1 || isset($translated[(int)$row['uid']]));
        }
        return array_values(array_map(static fn(array $row) => (int)$row['uid'], $rows));
    }

    private function firstCategory(int $product): int
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category_record_mm');
        return (int)$qb->select('uid_local')->from('sys_category_record_mm')->where(
            $qb->expr()->eq('uid_foreign', $qb->createNamedParameter($product, Connection::PARAM_INT)),
            $qb->expr()->eq('tablenames', $qb->createNamedParameter(ProductRowRepository::TABLE)),
            $qb->expr()->eq('fieldname', $qb->createNamedParameter('categories')),
        )->orderBy('sorting_foreign')->setMaxResults(1)->executeQuery()->fetchOne();
    }

    /** @return array<int, string> category uid => "Parent > Child" in the language (default-language titles as fallback) */
    private function categoryPaths(int $languageId): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category');
        $qb->setRestrictions(new FrontendRestrictionContainer($this->context));
        $rows = $qb->select('uid', 'pid', 'parent', 'title', 'sys_language_uid', 'l10n_parent')->from('sys_category')
            ->where($qb->expr()->in('sys_language_uid', array_unique([0, -1, $languageId])))
            ->executeQuery()->fetchAllAssociative();
        $nodes = [];
        foreach ($rows as $row) {
            if ((int)$row['sys_language_uid'] <= 0) {
                $nodes[(int)$row['uid']] ??= ['parent' => (int)$row['parent'], 'title' => (string)$row['title']];
            }
        }
        foreach ($rows as $row) {
            if ((int)$row['sys_language_uid'] > 0 && isset($nodes[(int)$row['l10n_parent']])) {
                $nodes[(int)$row['l10n_parent']]['title'] = (string)$row['title'];
            }
        }
        $paths = [];
        foreach ($nodes as $uid => $node) {
            $path = [];
            $seen = [];
            for ($current = $uid; isset($nodes[$current]) && !isset($seen[$current]); $current = $nodes[$current]['parent']) {
                $seen[$current] = true;
                array_unshift($path, $nodes[$current]['title']);
            }
            $paths[$uid] = implode(' > ', $path);
        }
        return $paths;
    }

    /** @param list<string> $codes @return list<int> uids of the attributes that exist, in the order of the codes */
    private function attributeUids(array $codes): array
    {
        $uids = [];
        foreach ($codes as $code) {
            try {
                $uids[] = $this->attributes->get($code)->uid;
            } catch (\Throwable) {
            }
        }
        return $uids;
    }

    /** First non-empty value of these attributes as text (option labels in the language). */
    private function attributeText(array $values, array $attributeUids, SiteLanguage $language): string
    {
        foreach ($attributeUids as $attribute) {
            $value = $values[$attribute] ?? null;
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $text = is_scalar($value) ? (string)$value : (string)($this->presenter->presentOne($attribute, $value, $language)?->text ?? '');
            $text = self::text($text);
            if ($text !== '') {
                return $text;
            }
        }
        return '';
    }

    /** Plain text: no tags, entities decoded, whitespace collapsed, at most 5000 characters (Google's limit). */
    private static function text(string $html): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</li>'], [' <br', ' </p>', ' </li>'], $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $text)), 0, 5000);
    }

    private static function absolute(string $url, string $baseUrl): string
    {
        if ($url === '' || preg_match('#^https?://#', $url)) {
            return $url;
        }
        $parts = parse_url($baseUrl);
        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/' . ltrim($url, '/');
    }
}

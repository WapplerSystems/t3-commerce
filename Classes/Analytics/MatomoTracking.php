<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Analytics;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Cart\View\CartView;
use WapplerSystems\Commerce\Catalog\CategoryPages;
use WapplerSystems\Commerce\Catalog\View\ProductDetail;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Store\StoreSettings;

/**
 * Matomo e-commerce tracking (site setting commerce.analytics.matomo): product and category views, cart updates and
 * orders go to window._paq. The site loads the Matomo tracker itself (own snippet or an extension) – the shop only
 * fills the queue, so it works with any Matomo integration and never sets cookies of its own.
 *
 * One script, Resources/Public/JavaScript/matomo.js, in the <head> before the page's own JavaScript (asset priority,
 * not deferred): Matomo takes a product view only together with the page view, so setEcommerceView must be in the
 * queue before the tracker snippet calls trackPageView. The data travels in data attributes of that script tag –
 * no inline script (CSP), and the asset state is cached with the page.
 *
 * Names and categories are those of the default language: the reports group one product under one name, whatever
 * language the visitor browsed in. Prices are the shop's (gross when the shop shows gross prices).
 */
final class MatomoTracking
{
    public const SCRIPT_ID = 'ws-commerce-matomo';
    public const SCRIPT = 'EXT:ws_commerce/Resources/Public/JavaScript/matomo.js';
    /** Matomo stores up to five categories per product */
    private const MAX_CATEGORIES = 5;

    /** @var array<int, array{sku: string, name: string, categories: list<string>}|null> */
    private array $products = [];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly AssetCollector $assetCollector,
        private readonly ProductRowRepository $productRows,
        private readonly CategoryPages $categoryPages,
    ) {}

    public static function enabled(?Site $site): bool
    {
        return $site instanceof Site && (bool)StoreSettings::of($site)->get('commerce.analytics.matomo', false);
    }

    /** The script on every page of the site (cart updates); the views and the order add their data to it. */
    public function register(array $data = []): void
    {
        $attributes = [];
        foreach ($data as $name => $value) {
            $attributes['data-wsc-matomo-' . $name] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        $this->assetCollector->addJavaScript(self::SCRIPT_ID, self::SCRIPT, $attributes, ['priority' => true]);
    }

    public function productView(?Site $site, ProductDetail $detail, int $productUid): void
    {
        if (!self::enabled($site)) {
            return;
        }
        $product = $this->product($productUid);
        if ($product === null) {
            return;
        }
        $price = $detail->product->price === null || $detail->product->onRequest ? null : (float)$detail->product->price->price;
        $this->register(['view' => $product + ['price' => $price]]);
    }

    /** A page dedicated to one category (product list or search limited to it): a category view. */
    public function categoryView(?Site $site, int $pageUid): void
    {
        if (!self::enabled($site) || $pageUid <= 0) {
            return;
        }
        $category = $this->categoryPages->categoryOf($pageUid);
        $title = $category > 0 ? ($this->categoryTitles([$category])[0] ?? '') : '';
        if ($title !== '') {
            $this->register(['view' => ['categories' => [$title]]]);
        }
    }

    /**
     * The order on the confirmation page. Matomo counts an order id once, a reload of the page does not count twice.
     *
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $items
     */
    public function order(?Site $site, array $order, array $items): void
    {
        if (!self::enabled($site) || ($order['status'] ?? '') === 'canceled') {
            return;
        }
        $lines = [];
        foreach ($items as $item) {
            $product = $this->product((int)($item['product'] ?? 0));
            $lines[] = [
                'sku' => (string)($item['sku'] ?? '') ?: ($product['sku'] ?? ''),
                'name' => $product['name'] ?? (string)($item['title'] ?? ''),
                'categories' => $product['categories'] ?? [],
                'price' => (float)($item['unit_price'] ?? 0),
                'quantity' => (int)($item['quantity'] ?? 0),
            ];
        }
        $this->register(['order' => [
            'id' => (string)($order['order_number'] ?? '') ?: (string)($order['uid'] ?? ''),
            'grandTotal' => (float)($order['grand_total'] ?? 0),
            'subTotal' => (float)($order['subtotal'] ?? 0),
            'tax' => (float)($order['tax_total'] ?? 0),
            'shipping' => (float)($order['shipping_total'] ?? 0),
            'discount' => (float)($order['discount_total'] ?? 0),
            'items' => $lines,
        ]]);
    }

    /**
     * The cart for trackEcommerceCartUpdate (summary endpoint, &analytics=1).
     *
     * @return array{total: float, items: list<array{sku: string, name: string, categories: list<string>, price: float, quantity: int}>}
     */
    public function cart(CartView $cart): array
    {
        $items = [];
        foreach ($cart->lines as $line) {
            if ($line->onRequest) {
                continue;
            }
            $product = $this->product($line->productUid);
            $items[] = [
                'sku' => $line->sku !== '' ? $line->sku : ($product['sku'] ?? ''),
                'name' => $product['name'] ?? $line->title,
                'categories' => $product['categories'] ?? [],
                'price' => (float)$line->unitPrice,
                'quantity' => $line->quantity,
            ];
        }
        return ['total' => (float)$cart->subtotal, 'items' => $items];
    }

    /**
     * SKU, name and categories of a product in the default language; a variant has the categories of its
     * configurable parent.
     *
     * @return array{sku: string, name: string, categories: list<string>}|null
     */
    public function product(int $uid): ?array
    {
        if ($uid <= 0) {
            return null;
        }
        if (!array_key_exists($uid, $this->products)) {
            $row = $this->productRows->findByUid($uid, false);
            if ($row === null) {
                return $this->products[$uid] = null;
            }
            $parent = (int)($row['parent'] ?? 0);
            $this->products[$uid] = [
                'sku' => (string)($row['sku'] ?? ''),
                'name' => (string)($row['title'] ?? ''),
                'categories' => $this->categoryTitles($this->categoriesOf($parent > 0 ? $parent : $uid)),
            ];
        }
        return $this->products[$uid];
    }

    /** @return list<int> */
    private function categoriesOf(int $product): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category_record_mm');
        return array_map('intval', $qb->select('uid_local')
            ->from('sys_category_record_mm')
            ->where(
                $qb->expr()->eq('uid_foreign', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->eq('tablenames', $qb->createNamedParameter(ProductRowRepository::TABLE)),
                $qb->expr()->eq('fieldname', $qb->createNamedParameter('categories')),
            )
            ->orderBy('sorting_foreign')->addOrderBy('uid_local')
            ->executeQuery()->fetchFirstColumn());
    }

    /**
     * Titles in the given order, default language, hidden/deleted ones left out.
     *
     * @param list<int> $uids
     * @return list<string>
     */
    private function categoryTitles(array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category');
        $titles = $qb->select('uid', 'title')
            ->from('sys_category')
            ->where($qb->expr()->in('uid', $qb->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)))
            ->executeQuery()->fetchAllKeyValue();
        $result = [];
        foreach ($uids as $uid) {
            $title = trim((string)($titles[$uid] ?? ''));
            if ($title !== '' && !in_array($title, $result, true)) {
                $result[] = $title;
            }
        }
        return array_slice($result, 0, self::MAX_CATEGORIES);
    }
}

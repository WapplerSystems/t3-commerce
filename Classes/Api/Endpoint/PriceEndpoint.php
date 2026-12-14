<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Api\Endpoint;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\JsonResponse;
use WapplerSystems\Commerce\Api\ApiException;
use WapplerSystems\Commerce\Api\ApiRequest;
use WapplerSystems\Commerce\Pricing\SitePriceRepository;
use WapplerSystems\Commerce\Product\ProductRowRepository;

/**
 * PATCH /v1/prices – {"items": [{"sku": "A-1", "price": "49.00", "special_price": "39.00" | null,
 * "special_from": "2026-12-20T00:00:00+01:00" | null, "special_to": … , "scope": "global" | "store"}]}.
 * scope global (default): the product's own prices; scope store: the store price of the store in the path / of the
 * key (Magento price scope "website") – the store's currency, created on first use. Only the given fields change.
 * Every item on its own; cached pages and the search index follow.
 */
final readonly class PriceEndpoint
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private CatalogWriter $catalog,
        private SitePriceRepository $sitePrices,
    ) {}

    public function update(ApiRequest $request): ResponseInterface
    {
        $items = CatalogWriter::items($request->body);
        $products = $this->catalog->productsBySku(array_column($items, 'sku'));
        $updated = [];
        $errors = [];
        $changed = [];
        foreach ($items as $index => $item) {
            $sku = trim((string)($item['sku'] ?? ''));
            $product = $products[strtoupper($sku)] ?? null;
            if ($product === null) {
                $errors[] = ['index' => $index, 'sku' => $sku, 'error' => 'unknown SKU'];
                continue;
            }
            try {
                $fields = self::fields($item);
            } catch (\InvalidArgumentException $e) {
                $errors[] = ['index' => $index, 'sku' => $sku, 'error' => $e->getMessage()];
                continue;
            }
            $uid = (int)$product['uid'];
            if (($item['scope'] ?? 'global') === 'store') {
                $store = $request->store();
                unset($fields['special_from'], $fields['special_to']);
                if ($fields === []) {
                    $errors[] = ['index' => $index, 'sku' => $sku, 'error' => 'store prices take "price" and "special_price"'];
                    continue;
                }
                $connection = $this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_siteprice');
                $existing = $connection->select(['uid'], 'tx_wscommerce_domain_model_siteprice', ['product' => $uid, 'site' => $store, 'deleted' => 0])->fetchOne();
                if ($existing === false) {
                    if (!array_key_exists('price', $fields)) {
                        $errors[] = ['index' => $index, 'sku' => $sku, 'error' => 'a new store price needs "price"'];
                        continue;
                    }
                    $connection->insert('tx_wscommerce_domain_model_siteprice', $fields + ['pid' => (int)$product['pid'], 'product' => $uid, 'site' => $store, 'tstamp' => time(), 'crdate' => time()]);
                } else {
                    $connection->update('tx_wscommerce_domain_model_siteprice', $fields + ['tstamp' => time()], ['uid' => (int)$existing]);
                }
            } else {
                if ($fields === []) {
                    $errors[] = ['index' => $index, 'sku' => $sku, 'error' => 'nothing to change'];
                    continue;
                }
                $this->connectionPool->getConnectionForTable(ProductRowRepository::TABLE)->update(ProductRowRepository::TABLE, $fields + ['tstamp' => time()], ['uid' => $uid]);
            }
            $changed[] = $uid;
            $updated[] = ['sku' => (string)$product['sku'], 'scope' => ($item['scope'] ?? 'global') === 'store' ? 'store' : 'global'] + array_map(static fn($v) => is_int($v) ? ($v > 0 ? date('c', $v) : null) : $v, $fields);
        }
        $this->sitePrices->reset();
        $this->catalog->changed($changed);
        if ($updated === [] && $errors !== []) {
            throw new ApiException(422, 'Nothing written', 'No item could be written.', array_combine(array_map(static fn(array $e) => 'items.' . $e['index'], $errors), array_column($errors, 'error')));
        }
        return new JsonResponse(['updated' => $updated, 'errors' => $errors]);
    }

    /**
     * @return array<string, string|int|null> column => value
     * @throws \InvalidArgumentException
     */
    private static function fields(array $item): array
    {
        $fields = [];
        foreach (['price', 'special_price'] as $field) {
            if (!array_key_exists($field, $item)) {
                continue;
            }
            $value = $item[$field];
            if ($value === null && $field === 'special_price') {
                $fields[$field] = null;
                continue;
            }
            if (!is_numeric($value) || (float)$value < 0 || (float)$value >= 1e9) {
                throw new \InvalidArgumentException(sprintf('"%s" must be a number ≥ 0', $field));
            }
            $fields[$field] = bcadd((string)$value, '0', 4);
        }
        foreach (['special_from', 'special_to'] as $field) {
            if (!array_key_exists($field, $item)) {
                continue;
            }
            if ($item[$field] === null || $item[$field] === '') {
                $fields[$field] = 0;
                continue;
            }
            try {
                $fields[$field] = (new \DateTimeImmutable((string)$item[$field]))->getTimestamp();
            } catch (\Exception) {
                throw new \InvalidArgumentException(sprintf('"%s" must be an ISO 8601 date/time', $field));
            }
        }
        return $fields;
    }
}

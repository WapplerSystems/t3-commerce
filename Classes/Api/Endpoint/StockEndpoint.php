<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Api\Endpoint;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\JsonResponse;
use WapplerSystems\Commerce\Api\ApiException;
use WapplerSystems\Commerce\Api\ApiRequest;
use WapplerSystems\Commerce\Inventory\StockRepository;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;

/**
 * PATCH /v1/stock – {"items": [{"sku": "A-1", "quantity": 12} | {"sku": "A-2", "adjust": -3}, …]} (up to 1000).
 * Sets the stock of the store's warehouse (the product's own quantity for a store without warehouse). Every item on
 * its own: unknown SKUs and products without own stock come back in "errors", the others are written. Cached pages
 * and the search index follow only where availability flipped (0 ↔ more), so a frequent ERP sync stays cheap.
 */
final readonly class StockEndpoint
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private StockRepository $stocks,
        private ProductTypeRegistry $types,
        private CatalogWriter $catalog,
    ) {}

    public function update(ApiRequest $request): ResponseInterface
    {
        $items = CatalogWriter::items($request->body);
        $warehouse = $this->stocks->stockForSite($request->store());
        $products = $this->catalog->productsBySku(array_column($items, 'sku'));
        $current = $warehouse > 0 ? $this->stocks->quantities(array_map(static fn(array $p) => (int)$p['uid'], array_values($products)), $warehouse) : [];
        $updated = [];
        $errors = [];
        $flipped = [];
        $connection = $this->connectionPool->getConnectionForTable(ProductRowRepository::TABLE);
        foreach ($items as $index => $item) {
            $sku = trim((string)($item['sku'] ?? ''));
            $product = $products[strtoupper($sku)] ?? null;
            $hasQuantity = array_key_exists('quantity', $item);
            if ($product === null) {
                $errors[] = ['index' => $index, 'sku' => $sku, 'error' => 'unknown SKU'];
                continue;
            }
            $type = (string)$product['product_type'];
            if (!$this->types->has($type) || !$this->types->get($type)->hasOwnStock()) {
                $errors[] = ['index' => $index, 'sku' => $sku, 'error' => sprintf('a %s product has no own stock', $type)];
                continue;
            }
            if ($hasQuantity === array_key_exists('adjust', $item) || !is_numeric($item[$hasQuantity ? 'quantity' : 'adjust']) || (int)$item[$hasQuantity ? 'quantity' : 'adjust'] != $item[$hasQuantity ? 'quantity' : 'adjust']) {
                $errors[] = ['index' => $index, 'sku' => $sku, 'error' => 'give either "quantity" (whole number) or "adjust" (whole number)'];
                continue;
            }
            $uid = (int)$product['uid'];
            $before = $warehouse > 0 ? (int)($current[$uid] ?? 0) : (int)$product['stock'];
            $connection->beginTransaction();
            try {
                $after = $this->stocks->set($connection, $uid, $warehouse, $hasQuantity ? (int)$item['quantity'] : null, $hasQuantity ? 0 : (int)$item['adjust']);
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                throw $e;
            }
            $current[$uid] = $after;
            $product['stock'] = $after;
            $products[strtoupper($sku)] = $product;
            if (($before > 0) !== ($after > 0)) {
                $flipped[] = $uid;
            }
            $updated[] = ['sku' => (string)$product['sku'], 'quantity' => $after];
        }
        $this->catalog->changed($flipped);
        if ($updated === [] && $errors !== []) {
            throw new ApiException(422, 'Nothing written', 'No item could be written.', array_combine(array_map(static fn(array $e) => 'items.' . $e['index'], $errors), array_column($errors, 'error')));
        }
        return new JsonResponse(['store' => $request->store(), 'warehouse' => $warehouse, 'updated' => $updated, 'errors' => $errors]);
    }
}

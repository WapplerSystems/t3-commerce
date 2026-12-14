<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Api\Endpoint;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Api\ApiException;
use WapplerSystems\Commerce\Api\ApiRequest;
use WapplerSystems\Commerce\ImportExport\ProductCsv;
use WapplerSystems\Commerce\ImportExport\ProductExporter;
use WapplerSystems\Commerce\ImportExport\ProductImporter;
use WapplerSystems\Commerce\Inventory\StockRepository;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Store\StoreScope;

/**
 * Products in the format of the CSV import/export (README "Product CSV"): the columns as keys, values as in a file
 * ("|" for lists, "Parent/Child" category paths, tier prices "10:9.50@Group#store", option labels). GET returns that,
 * PUT takes it – one format for files and API. In JSON a missing key leaves a field as it is, null empties it.
 *
 * Writes run the CSV importer (same validation, DataHandler with history, slugs and reindex) as the backend user set
 * on the key, into the key's product folder – products are identified by SKU in that folder.
 */
final readonly class ProductEndpoint
{
    private const MAX_BATCH = 200;

    public function __construct(
        private ConnectionPool $connectionPool,
        private ProductExporter $exporter,
        private ProductImporter $importer,
        private StockRepository $stocks,
        private LanguageServiceFactory $languageServiceFactory,
    ) {}

    /** GET /v1/products – products sold in the store; updated_since, type, limit (1–200, default 50), cursor */
    public function list(ApiRequest $request): ResponseInterface
    {
        $store = $request->store();
        $limit = $request->int('limit', 50, 1, 200);
        $qb = $this->query($store);
        $qb->setMaxResults($limit + 1);
        $updated = $request->time('updated_since');
        if ($updated !== null) {
            $qb->andWhere($qb->expr()->gte('tstamp', $qb->createNamedParameter($updated, Connection::PARAM_INT)));
        }
        $type = (string)($request->query['type'] ?? '');
        if ($type !== '') {
            $qb->andWhere($qb->expr()->in('product_type', $qb->createNamedParameter(explode(',', $type), \Doctrine\DBAL\ArrayParameterType::STRING)));
        }
        $cursor = (string)($request->query['cursor'] ?? '');
        if ($cursor !== '') {
            $after = base64_decode($cursor, true);
            if ($after === false || !ctype_digit($after)) {
                throw new ApiException(400, 'Bad request', '', ['cursor' => 'invalid']);
            }
            $qb->andWhere($qb->expr()->gt('uid', $qb->createNamedParameter((int)$after, Connection::PARAM_INT)));
        }
        $rows = $qb->executeQuery()->fetchAllAssociative();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return new JsonResponse([
            'data' => $this->records($rows, $store),
            'next_cursor' => $more ? base64_encode((string)$rows[count($rows) - 1]['uid']) : null,
        ]);
    }

    /** GET /v1/products/{sku} */
    public function show(ApiRequest $request): ResponseInterface
    {
        $store = $request->store();
        $qb = $this->query($store);
        $row = $qb->andWhere($qb->expr()->eq('sku', $qb->createNamedParameter($request->params['sku'] ?? '')))->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new ApiException(404, 'Not found', 'No such product in this store.');
        }
        return new JsonResponse($this->records([$row], $store)[0]);
    }

    /**
     * PUT /v1/products/{sku} – one product (created if the SKU is new in the key's folder);
     * PUT /v1/products – {"items": [...]} up to 200, each with "sku".
     * Optional per product: "stores": {"<site>": {...}}, "translations": {"<language id>": {...}}.
     */
    public function put(ApiRequest $request): ResponseInterface
    {
        $single = isset($request->params['sku']);
        $items = $single ? [$request->body + ['sku' => $request->params['sku']]] : CatalogWriter::items($request->body);
        if (count($items) > self::MAX_BATCH) {
            throw new ApiException(413, 'Too many items', sprintf('At most %d products per request.', self::MAX_BATCH));
        }
        if ($single && strcasecmp((string)$items[0]['sku'], (string)$request->params['sku']) !== 0) {
            throw new ApiException(422, 'Unprocessable', '', ['sku' => 'differs from the SKU in the path']);
        }
        $key = $request->key;
        if ($key->backendUser <= 0 || $key->productFolder <= 0) {
            throw new ApiException(403, 'Forbidden', 'Product writes need a backend user and a product folder on the key.');
        }
        [$file, $lines] = $this->csv($items);
        try {
            $result = $this->asBackendUser($key->backendUser, fn() => $this->importer->import($file, $key->productFolder));
        } finally {
            @unlink($file);
        }
        // errors by line → by item (index)
        $errors = [];
        foreach ($result->errors as $line => $messages) {
            $index = $lines[(int)$line] ?? null;
            foreach ((array)$messages as $message) {
                $errors[] = ['index' => $index, 'sku' => $index !== null ? (string)$items[$index]['sku'] : '', 'error' => (string)$message];
            }
        }
        // a product row written counts even when one of its store / language rows failed (reported in "errors")
        if ($result->created + $result->updated === 0 && $errors !== []) {
            $byItem = [];
            foreach ($errors as $error) {
                $byItem['items.' . $error['index']][] = $error['error'];
            }
            throw new ApiException(422, 'Nothing written', 'No product could be written.', array_map(static fn(array $m) => implode('; ', $m), $byItem));
        }
        $body = ['created' => $result->created, 'updated' => $result->updated, 'errors' => $errors];
        if ($single) {
            $qb = $this->connectionPool->getQueryBuilderForTable(ProductRowRepository::TABLE);
            $qb->getRestrictions()->removeAll()->add(new \TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction());
            $row = $qb->select('*')->from(ProductRowRepository::TABLE)->where(
                $qb->expr()->eq('sku', $qb->createNamedParameter($items[0]['sku'])),
                $qb->expr()->eq('pid', $qb->createNamedParameter($key->productFolder, Connection::PARAM_INT)),
                $qb->expr()->eq('sys_language_uid', 0),
            )->executeQuery()->fetchAssociative();
            $body['product'] = $row !== false ? $this->records([$row], $key->stores[0] ?? '')[0] : null;
        }
        return new JsonResponse($body, $result->created > 0 && $result->updated === 0 ? 201 : 200);
    }

    /** @return list<array<string, mixed>> */
    private function records(array $rows, string $store): array
    {
        $warehouse = $store !== '' ? $this->stocks->stockForSite($store) : 0;
        $quantities = $warehouse > 0 ? $this->stocks->quantities(array_map(static fn(array $r) => (int)$r['uid'], $rows), $warehouse) : [];
        $byUid = array_column($rows, null, 'uid');
        $result = [];
        foreach ($this->exporter->records($rows) as $uid => $record) {
            $main = array_filter($record['main'], static fn($v) => $v !== '');
            unset($main['store'], $main['language']);
            $result[] = [
                'id' => $uid,
                'updated_at' => date('c', (int)$byUid[$uid]['tstamp']),
                // the store's available quantity (its warehouse; else the product's own)
                'store_stock' => $warehouse > 0 ? (int)($quantities[$uid] ?? 0) : (int)$byUid[$uid]['stock'],
            ] + $main + [
                // objects even when empty ({} not [] in JSON): keyed by store / language id
                'stores' => (object)array_map(static fn(array $r) => array_diff_key(array_filter($r, static fn($v) => $v !== ''), ['sku' => 1, 'store' => 1]), $record['stores']),
                'translations' => (object)array_map(static fn(array $r) => array_diff_key(array_filter($r, static fn($v) => $v !== ''), ['sku' => 1, 'language' => 1]), $record['languages']),
            ];
        }
        return $result;
    }

    private function query(string $store): \TYPO3\CMS\Core\Database\Query\QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(ProductRowRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new \TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction());
        return $qb->select('*')->from(ProductRowRepository::TABLE)
            ->where($qb->expr()->eq('sys_language_uid', 0), StoreScope::constraint($qb, $store, '', true))
            ->orderBy('parent')->addOrderBy('uid');
    }

    /**
     * The items as an import file. null → "__EMPTY__" (empty the field), arrays → "|" lists.
     *
     * @return array{0: string, 1: array<int, int>} file, line number => item index
     */
    private function csv(array $items): array
    {
        $rows = [];
        $lines = [];
        $flat = static function (mixed $value): string {
            return match (true) {
                $value === null => ProductCsv::EMPTY,
                is_bool($value) => $value ? '1' : '0',
                is_array($value) => implode(ProductCsv::LIST, array_map('strval', $value)),
                default => (string)$value,
            };
        };
        foreach ($items as $index => $item) {
            $sku = trim((string)($item['sku'] ?? ''));
            if ($sku === '') {
                throw new ApiException(422, 'Unprocessable', '', ['items.' . $index . '.sku' => 'required']);
            }
            $main = array_map($flat, array_diff_key($item, ['stores' => 1, 'translations' => 1, 'store' => 1, 'language' => 1, 'id' => 1, 'updated_at' => 1, 'store_stock' => 1]));
            $lines[count($rows) + 2] = $index;
            $rows[] = $main;
            foreach ((array)($item['stores'] ?? []) as $site => $storeRow) {
                $lines[count($rows) + 2] = $index;
                $rows[] = ['sku' => $sku, 'store' => (string)$site] + array_map($flat, (array)$storeRow);
            }
            foreach ((array)($item['translations'] ?? []) as $language => $languageRow) {
                $lines[count($rows) + 2] = $index;
                $rows[] = ['sku' => $sku, 'language' => (string)$language] + array_map($flat, (array)$languageRow);
            }
        }
        $header = array_values(array_unique(array_merge(...array_map('array_keys', $rows))));
        $file = GeneralUtility::tempnam('wsc_api_', '.csv');
        $handle = fopen($file, 'w');
        fputcsv($handle, $header, ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(static fn(string $c) => $row[$c] ?? '', $header), ';', '"', '');
        }
        fclose($handle);
        return [$file, $lines];
    }

    /** Runs $callback as the key's backend user (DataHandler permissions and history), restores the globals after. */
    private function asBackendUser(int $uid, callable $callback): mixed
    {
        $user = GeneralUtility::makeInstance(BackendUserAuthentication::class);
        $user->setBeUserByUid($uid);
        if (!is_array($user->user) || (int)($user->user['disable'] ?? 0) === 1 || (int)($user->user['deleted'] ?? 0) === 1) {
            throw new ApiException(403, 'Forbidden', 'The backend user of the key is missing or disabled.');
        }
        $user->fetchGroupData();
        $previousUser = $GLOBALS['BE_USER'] ?? null;
        $previousLang = $GLOBALS['LANG'] ?? null;
        $GLOBALS['BE_USER'] = $user;
        $GLOBALS['LANG'] = $this->languageServiceFactory->createFromUserPreferences($user);
        try {
            return $callback();
        } finally {
            $GLOBALS['BE_USER'] = $previousUser;
            $GLOBALS['LANG'] = $previousLang;
        }
    }
}

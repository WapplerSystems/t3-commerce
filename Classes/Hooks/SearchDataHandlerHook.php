<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\DataHandling\DataHandler;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;
use WapplerSystems\Commerce\Search\SearchIndexQueue;

/**
 * Backend changes that affect the product search index: products (save, hide, delete, move, translate), their tier
 * prices → those products; price rules, attributes, options, categories → everything (prices, labels, settings).
 * Collected per DataHandler run, sent once at the end.
 */
final class SearchDataHandlerHook
{
    private const PRODUCT_CHILDREN = ['tx_wscommerce_domain_model_tierprice' => 'product'];
    private const EVERYTHING = [PriceRuleRepository::TABLE, 'tx_wscommerce_domain_model_attribute', 'tx_wscommerce_domain_model_attributeoption', 'sys_category'];

    public function __construct(private readonly SearchIndexQueue $queue) {}

    public function processDatamap_afterAllOperations(DataHandler $dataHandler): void
    {
        $this->collect($dataHandler, $dataHandler->datamap);
    }

    public function processCmdmap_afterFinish(DataHandler $dataHandler): void
    {
        $this->collect($dataHandler, $dataHandler->cmdmap);
    }

    private function collect(DataHandler $dataHandler, array $map): void
    {
        $products = [];
        foreach ($map as $table => $records) {
            if (in_array($table, self::EVERYTHING, true)) {
                $this->queue->everything();
                return;
            }
            foreach (array_keys($records) as $id) {
                $uid = is_numeric($id) ? (int)$id : (int)($dataHandler->substNEWwithIDs[$id] ?? 0);
                if ($uid <= 0) {
                    continue;
                }
                if ($table === ProductRowRepository::TABLE) {
                    $products[] = $uid;
                } elseif (isset(self::PRODUCT_CHILDREN[$table])) {
                    $row = \TYPO3\CMS\Backend\Utility\BackendUtility::getRecord($table, $uid, self::PRODUCT_CHILDREN[$table], '', false);
                    $products[] = (int)($row[self::PRODUCT_CHILDREN[$table]] ?? 0);
                }
            }
        }
        $this->queue->products($products);
    }
}

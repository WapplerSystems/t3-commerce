<?php

use WapplerSystems\Commerce\Controller\Backend\AttributeSetModuleController;
use WapplerSystems\Commerce\Controller\Backend\ImportModuleController;
use WapplerSystems\Commerce\Controller\Backend\OrderModuleController;
use WapplerSystems\Commerce\Controller\Backend\ProductModuleController;
use WapplerSystems\Commerce\Controller\Backend\ReportModuleController;

return [
    // main module "Shop"; further shop modules (products, customers) become its submodules
    'commerce' => [
        'labels' => [
            'title' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_main.title',
            'description' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_main.description',
        ],
        'iconIdentifier' => 'module-commerce',
        'position' => ['after' => 'web'],
    ],
    // products of the folder chosen in the page tree (Magento: Catalog > Products); editing opens the record form
    'commerce_products' => [
        'parent' => 'commerce',
        'access' => 'user',
        'path' => '/module/commerce/products',
        'iconIdentifier' => 'module-commerce-products',
        'labels' => [
            'title' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_products.title',
            'description' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_products.description',
            'shortDescription' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_products.shortDescription',
        ],
        'navigationComponent' => '@typo3/backend/tree/page-tree-element',
        'routes' => [
            '_default' => [
                'target' => ProductModuleController::class . '::handleRequest',
            ],
        ],
    ],
    // orders of the folder chosen in the page tree: access by page permissions like the list module
    'commerce_orders' => [
        'parent' => 'commerce',
        'access' => 'user',
        'path' => '/module/commerce/orders',
        'iconIdentifier' => 'module-commerce-orders',
        'labels' => [
            'title' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_orders.title',
            'description' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_orders.description',
            'shortDescription' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_orders.shortDescription',
        ],
        'navigationComponent' => '@typo3/backend/tree/page-tree-element',
        'routes' => [
            '_default' => [
                'target' => OrderModuleController::class . '::handleRequest',
            ],
        ],
    ],
    // sales reports of the order folder chosen in the page tree
    'commerce_reports' => [
        'parent' => 'commerce',
        'access' => 'user',
        'path' => '/module/commerce/reports',
        'iconIdentifier' => 'module-commerce-reports',
        'labels' => [
            'title' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_reports.title',
            'description' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_reports.description',
            'shortDescription' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_reports.shortDescription',
        ],
        'navigationComponent' => '@typo3/backend/tree/page-tree-element',
        'routes' => [
            '_default' => [
                'target' => ReportModuleController::class . '::handleRequest',
            ],
        ],
    ],
    // attribute sets of the folder chosen in the page tree: groups and their attributes (Magento's set editor)
    'commerce_attributesets' => [
        'parent' => 'commerce',
        'access' => 'user',
        'path' => '/module/commerce/attribute-sets',
        'iconIdentifier' => 'module-commerce-attributesets',
        'labels' => [
            'title' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_attributesets.title',
            'description' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_attributesets.description',
            'shortDescription' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_attributesets.shortDescription',
        ],
        'navigationComponent' => '@typo3/backend/tree/page-tree-element',
        'routes' => [
            '_default' => [
                'target' => AttributeSetModuleController::class . '::handleRequest',
            ],
        ],
    ],
    // product CSV import/export of the folder chosen in the page tree (Magento: System > Data Transfer)
    'commerce_import' => [
        'parent' => 'commerce',
        'access' => 'user',
        'path' => '/module/commerce/import',
        'iconIdentifier' => 'module-commerce-import',
        'labels' => [
            'title' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_import.title',
            'description' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_import.description',
            'shortDescription' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:mlang_import.shortDescription',
        ],
        'navigationComponent' => '@typo3/backend/tree/page-tree-element',
        'routes' => [
            '_default' => [
                'target' => ImportModuleController::class . '::handleRequest',
            ],
        ],
    ],
];

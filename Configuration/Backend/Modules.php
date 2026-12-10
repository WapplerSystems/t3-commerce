<?php

use WapplerSystems\Commerce\Controller\Backend\OrderModuleController;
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
];

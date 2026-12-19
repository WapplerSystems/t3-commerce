<?php

defined('TYPO3') or die();

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_be.xlf:';

\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addTcaSelectItemGroup('tt_content', 'CType', 'commerce', $ll . 'group.commerce');

$listType = \TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin(
    'WsCommerce',
    'ProductList',
    $ll . 'plugin.productlist.title',
    'content-store',
    'commerce',
    $ll . 'plugin.productlist.description',
    'FILE:EXT:ws_commerce/Configuration/FlexForms/ProductList.xml',
);
\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addToAllTCAtypes(
    'tt_content',
    // folders with the products ("Record Storage Page"); Extbase maps them to persistence.storagePid
    'pages, recursive',
    $listType,
    'after:pi_flexform'
);

$searchType = \TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin(
    'WsCommerce',
    'ProductSearch',
    $ll . 'plugin.productsearch.title',
    'actions-search',
    'commerce',
    $ll . 'plugin.productsearch.description',
    'FILE:EXT:ws_commerce/Configuration/FlexForms/ProductSearch.xml',
);
\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addToAllTCAtypes('tt_content', 'pages, recursive', $searchType, 'after:pi_flexform');

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin(
    'WsCommerce',
    'ProductDetail',
    $ll . 'plugin.productdetail.title',
    'content-widget-image',
    'commerce',
    $ll . 'plugin.productdetail.description',
);

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin(
    'WsCommerce',
    'Quote',
    $ll . 'plugin.quote.title',
    'actions-document-edit',
    'commerce',
    $ll . 'plugin.quote.description',
);

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin(
    'WsCommerce',
    'RecentlyViewed',
    $ll . 'plugin.recent.title',
    'actions-history',
    'commerce',
    $ll . 'plugin.recent.description',
);

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin(
    'WsCommerce',
    'ProductCompare',
    $ll . 'plugin.compare.title',
    'actions-viewmode-list',
    'commerce',
    $ll . 'plugin.compare.description',
);

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin(
    'WsCommerce',
    'Withdrawal',
    $ll . 'plugin.withdrawal.title',
    'actions-undo',
    'commerce',
    $ll . 'plugin.withdrawal.description',
);

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin(
    'WsCommerce',
    'Cart',
    $ll . 'plugin.cart.title',
    'content-store',
    'commerce',
    $ll . 'plugin.cart.description',
);

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin(
    'WsCommerce',
    'MiniCart',
    $ll . 'plugin.minicart.title',
    'content-store',
    'commerce',
    $ll . 'plugin.minicart.description',
);

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin(
    'WsCommerce',
    'Checkout',
    $ll . 'plugin.checkout.title',
    'content-store',
    'commerce',
    $ll . 'plugin.checkout.description',
);

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin(
    'WsCommerce',
    'Account',
    $ll . 'plugin.account.title',
    'content-store',
    'commerce',
    $ll . 'plugin.account.description',
);

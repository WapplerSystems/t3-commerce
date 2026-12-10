<?php

defined('TYPO3') or die();

// copy values with the product, remove them on hard delete (the value tables have no foreign keys)
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['ws_commerce']
    = \WapplerSystems\Commerce\Hooks\DataHandlerValueHook::class;

// unique attribute codes, no storage-type change while values exist
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['ws_commerce']
    = \WapplerSystems\Commerce\Hooks\AttributeDataHandlerHook::class;

// frontend plugins (content elements wscommerce_productlist / wscommerce_productdetail)
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'ProductList',
    [\WapplerSystems\Commerce\Controller\ProductController::class => 'list'],
    [],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'ProductDetail',
    [\WapplerSystems\Commerce\Controller\ProductController::class => 'show'],
    [],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);
// cart page: never cached
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'Cart',
    [\WapplerSystems\Commerce\Controller\CartController::class => 'show,add,update,remove'],
    [\WapplerSystems\Commerce\Controller\CartController::class => 'show,add,update,remove'],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);
// mini cart for the page header: cached, filled by cart-sync.js
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'MiniCart',
    [\WapplerSystems\Commerce\Controller\CartController::class => 'mini'],
    [],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);

<?php

defined('TYPO3') or die();

// copy values with the product, remove them on hard delete (the value tables have no foreign keys)
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['ws_commerce']
    = \WapplerSystems\Commerce\Hooks\DataHandlerValueHook::class;

// unique attribute codes, no storage-type change while values exist
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['ws_commerce']
    = \WapplerSystems\Commerce\Hooks\AttributeDataHandlerHook::class;
// product search index: changed products, rules, attributes → reindex message
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['ws_commerce_search']
    = \WapplerSystems\Commerce\Hooks\SearchDataHandlerHook::class;
// deleting a configurable product deletes its variants
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['ws_commerce_variants']
    = \WapplerSystems\Commerce\Hooks\VariantDeleteHook::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['ws_commerce_search']
    = \WapplerSystems\Commerce\Hooks\SearchDataHandlerHook::class;
// readable weight rates of shipping methods
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['ws_commerce_shipping']
    = \WapplerSystems\Commerce\Hooks\ShippingMethodDataHandlerHook::class;
// API keys: random secret on creation / regeneration, stored as hash only
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['ws_commerce_apikey']
    = \WapplerSystems\Commerce\Hooks\ApiKeyDataHandlerHook::class;
// webhooks: signing secret, test event, sending a delivery again
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['ws_commerce_webhook']
    = \WapplerSystems\Commerce\Hooks\WebhookDataHandlerHook::class;
// coupon codes: unique over rules and series, the series generator of the rule form
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['ws_commerce_coupon']
    = \WapplerSystems\Commerce\Hooks\PriceRuleDataHandlerHook::class;
// moderated reviews: average and count on the product
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['ws_commerce_review']
    = \WapplerSystems\Commerce\Hooks\ReviewDataHandlerHook::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['ws_commerce_review']
    = \WapplerSystems\Commerce\Hooks\ReviewDataHandlerHook::class;
// attribute values in the product form: virtual fields (FormDataProvider) saved through ProductValueService
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['ws_commerce_attributes']
    = \WapplerSystems\Commerce\Hooks\ProductAttributeDataHandlerHook::class;
$GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['formDataGroup']['tcaDatabaseRecord'][\WapplerSystems\Commerce\Backend\Form\ProductAttributeFields::class] = [
    'depends' => [
        \TYPO3\CMS\Backend\Form\FormDataProvider\DatabaseLanguageRows::class,
        \TYPO3\CMS\Backend\Form\FormDataProvider\TcaColumnsOverrides::class,
        \TYPO3\CMS\Backend\Form\FormDataProvider\TcaTypesCtrlOverrides::class,
    ],
    'before' => [\TYPO3\CMS\Backend\Form\FormDataProvider\DatabaseRowDateTimeFields::class],
];
// deleting a frontend user deletes their address book
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['ws_commerce_customer']
    = \WapplerSystems\Commerce\Hooks\CustomerDataHandlerHook::class;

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
// product search (Meilisearch): never cached; its arguments are free combinations and need no cHash
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'ProductSearch',
    [\WapplerSystems\Commerce\Controller\ProductController::class => 'search'],
    [\WapplerSystems\Commerce\Controller\ProductController::class => 'search'],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);
$GLOBALS['TYPO3_CONF_VARS']['FE']['cacheHash']['excludedParameters'][] = '^tx_wscommerce_productsearch[';

// cart page: never cached
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'Cart',
    [\WapplerSystems\Commerce\Controller\CartController::class => 'show,add,update,remove,coupon'],
    [\WapplerSystems\Commerce\Controller\CartController::class => 'show,add,update,remove,coupon'],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);
// mini cart for the page header: cached, filled by cart-sync.js
// quote request (cart sent as a request): never cached
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'Quote',
    [\WapplerSystems\Commerce\Controller\QuoteController::class => 'form'],
    [\WapplerSystems\Commerce\Controller\QuoteController::class => 'form'],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);
// recently viewed: not cached (the list lives in a cookie of the visitor)
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'RecentlyViewed',
    [\WapplerSystems\Commerce\Controller\RecentlyViewedController::class => 'show'],
    [\WapplerSystems\Commerce\Controller\RecentlyViewedController::class => 'show'],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);
// withdrawal function (EU directive 2023/2673): never cached
// compare list: not cached (the list lives in a cookie of the visitor)
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'ProductCompare',
    [\WapplerSystems\Commerce\Controller\CompareController::class => 'show,add,remove,clear'],
    [\WapplerSystems\Commerce\Controller\CompareController::class => 'show,add,remove,clear'],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'Withdrawal',
    [\WapplerSystems\Commerce\Controller\WithdrawalController::class => 'form'],
    [\WapplerSystems\Commerce\Controller\WithdrawalController::class => 'form'],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);
// "write a review" (EXT:form): not cached inside the cached detail page, see lib.commerceReviewForm
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'ReviewForm',
    [\WapplerSystems\Commerce\Controller\ReviewFormController::class => 'form'],
    [\WapplerSystems\Commerce\Controller\ReviewFormController::class => 'form'],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);

// add-to-cart with custom options (EXT:form): not cached inside the cached detail page, see lib.commerceProductOptions
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'ProductOptions',
    [\WapplerSystems\Commerce\Controller\ProductOptionsController::class => 'form'],
    [\WapplerSystems\Commerce\Controller\ProductOptionsController::class => 'form'],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'MiniCart',
    [\WapplerSystems\Commerce\Controller\CartController::class => 'mini'],
    [],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);

// checkout page: never cached
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'Checkout',
    [\WapplerSystems\Commerce\Controller\CheckoutController::class => 'show,update,confirmation'],
    [\WapplerSystems\Commerce\Controller\CheckoutController::class => 'show,update,confirmation'],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);

// customer account (felogin does the login): orders, downloads, order again; never cached
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
    'WsCommerce',
    'Account',
    [\WapplerSystems\Commerce\Controller\AccountController::class => 'list,show,reorder,addresses,editAddress,deleteAddress,defaultAddress,wishlist,wishlistAdd,wishlistRemove,privacy,export,deleteAccount'],
    [\WapplerSystems\Commerce\Controller\AccountController::class => 'list,show,reorder,addresses,editAddress,deleteAddress,defaultAddress,wishlist,wishlistAdd,wishlistRemove,privacy,export,deleteAccount'],
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
);

// order mails (FluidEmail): own templates and layout; a site package overrides them with a higher key
$GLOBALS['TYPO3_CONF_VARS']['MAIL']['templateRootPaths'][1765500] = 'EXT:ws_commerce/Resources/Private/Templates/Email/';
$GLOBALS['TYPO3_CONF_VARS']['MAIL']['layoutRootPaths'][1765500] = 'EXT:ws_commerce/Resources/Private/Layouts/Email/';

// condition trees of the cart rules (conditions / actions)
// variants tab of a configurable product
$GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['nodeRegistry'][1797440001] = [
    'nodeName' => 'wscommerceVariantList',
    'priority' => 40,
    'class' => \WapplerSystems\Commerce\Backend\Form\Element\VariantListElement::class,
];
$GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['nodeRegistry'][1765720001] = [
    'nodeName' => 'wscommerceRuleConditions',
    'priority' => 40,
    'class' => \WapplerSystems\Commerce\Backend\Form\Element\RuleConditionsElement::class,
];

// product feed (ProductFeedMiddleware): built once per commerce.feed.lifetime; group "pages" so cache:flush empties it
// rendered product search results (Search\SearchResultCache); group "pages": flushed with the product cache tags.
// Default backend is the database – point it to Redis in larger stores. Key by key: a backend configured in
// settings.php must not drop the group, or product changes would no longer reach the cached results.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['ws_commerce_search']['frontend'] ??= \TYPO3\CMS\Core\Cache\Frontend\VariableFrontend::class;
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['ws_commerce_search']['groups'] ??= ['pages'];
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['ws_commerce_feed'] ??= [
    'frontend' => \TYPO3\CMS\Core\Cache\Frontend\VariableFrontend::class,
    'backend' => \TYPO3\CMS\Core\Cache\Backend\FileBackend::class,
    'groups' => ['pages'],
];

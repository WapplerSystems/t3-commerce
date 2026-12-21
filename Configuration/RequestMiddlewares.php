<?php

return [
    'frontend' => [
        // shop API on its own site (set wapplersystems/commerce-api): answers every request there as JSON – before the
        // frontend authentication (no session, no cookies) and before any page resolution
        'wapplersystems/commerce/api' => [
            'target' => \WapplerSystems\Commerce\Api\ApiMiddleware::class,
            'after' => ['typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/authentication', 'typo3/cms-frontend/base-redirect-resolver', 'typo3/cms-frontend/page-resolver', 'wapplersystems/commerce/store'],
        ],
        // current store (site) for prices, catalog and rules: before every commerce middleware and the plugins
        'wapplersystems/commerce/store' => [
            'target' => \WapplerSystems\Commerce\Store\StoreMiddleware::class,
            'after' => ['typo3/cms-frontend/site'],
            'before' => [
                'typo3/cms-frontend/page-resolver',
                'wapplersystems/commerce/cart',
                'wapplersystems/commerce/download',
                'wapplersystems/commerce/invoice',
                'wapplersystems/commerce/search-suggest',
                'wapplersystems/commerce/payment',
                'wapplersystems/commerce/alert',
                'wapplersystems/commerce/currency',
                'wapplersystems/commerce/feed',
            ],
        ],
        'wapplersystems/commerce/cart' => [
            'target' => \WapplerSystems\Commerce\Cart\Middleware\CartMiddleware::class,
            'after' => ['typo3/cms-frontend/authentication', 'typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
        // bought files: <site base>_commerce/download/<token>, before the page resolver (no page, no cHash);
        // after the authentication for downloads from the customer account
        'wapplersystems/commerce/download' => [
            'target' => \WapplerSystems\Commerce\Download\DownloadMiddleware::class,
            'after' => ['typo3/cms-frontend/authentication', 'typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
        // invoices: <site base>_commerce/invoice/<token> and …/invoice/account/<uid> (logged-in owner)
        'wapplersystems/commerce/invoice' => [
            'target' => \WapplerSystems\Commerce\Invoice\InvoiceMiddleware::class,
            'after' => ['typo3/cms-frontend/authentication', 'typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
        // search suggestions: <site base>_commerce/search/suggest (after the authentication: customer group prices)
        'wapplersystems/commerce/search-suggest' => [
            'target' => \WapplerSystems\Commerce\Search\SuggestResponder::class,
            'after' => ['typo3/cms-frontend/authentication', 'typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
        // online payment: return, cancel, retry, webhook (and the test provider's page)
        'wapplersystems/commerce/payment' => [
            'target' => \WapplerSystems\Commerce\Payment\PaymentMiddleware::class,
            'after' => ['typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
        // product alerts: subscribe (form of the cached detail page), confirm and unsubscribe links of the mails
        'wapplersystems/commerce/alert' => [
            'target' => \WapplerSystems\Commerce\Alert\AlertMiddleware::class,
            'after' => ['typo3/cms-frontend/authentication', 'typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/base-redirect-resolver', 'typo3/cms-frontend/page-resolver'],
        ],
        // product feed for Google Merchant Center and price portals: <language base>_commerce/feed/products.xml|csv
        'wapplersystems/commerce/feed' => [
            'target' => \WapplerSystems\Commerce\Feed\ProductFeedMiddleware::class,
            'after' => ['typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/base-redirect-resolver', 'typo3/cms-frontend/page-resolver'],
        ],
        // display currencies: rates as JSON for currency.js (catalog pages stay cached)
        'wapplersystems/commerce/currency' => [
            'target' => \WapplerSystems\Commerce\Currency\CurrencyMiddleware::class,
            'after' => ['typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/base-redirect-resolver', 'typo3/cms-frontend/page-resolver'],
        ],
    ],
];

<?php

return [
    'frontend' => [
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
    ],
];

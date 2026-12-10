<?php

return [
    'frontend' => [
        'wapplersystems/commerce/cart' => [
            'target' => \WapplerSystems\Commerce\Cart\Middleware\CartMiddleware::class,
            'after' => ['typo3/cms-frontend/authentication', 'typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
        // bought files: <site base>_commerce/download/<token>, before the page resolver (no page, no cHash)
        'wapplersystems/commerce/download' => [
            'target' => \WapplerSystems\Commerce\Download\DownloadMiddleware::class,
            'after' => ['typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
    ],
];

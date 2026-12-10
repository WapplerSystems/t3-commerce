<?php

return [
    'frontend' => [
        'wapplersystems/commerce/cart' => [
            'target' => \WapplerSystems\Commerce\Cart\Middleware\CartMiddleware::class,
            'after' => ['typo3/cms-frontend/authentication', 'typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
    ],
];

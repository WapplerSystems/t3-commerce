<?php

use TYPO3\CMS\Core\Imaging\IconProvider\SvgIconProvider;

return [
    'module-commerce' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:ws_commerce/Resources/Public/Icons/module-commerce.svg',
    ],
    'module-commerce-orders' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:ws_commerce/Resources/Public/Icons/module-commerce-orders.svg',
    ],
    'module-commerce-reports' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:ws_commerce/Resources/Public/Icons/module-commerce-reports.svg',
    ],
    'module-commerce-import' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:ws_commerce/Resources/Public/Icons/module-commerce-import.svg',
    ],
    'module-commerce-attributesets' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:ws_commerce/Resources/Public/Icons/module-commerce-attributesets.svg',
    ],
];

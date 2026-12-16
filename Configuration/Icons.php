<?php

use TYPO3\CMS\Core\Imaging\IconProvider\SvgIconProvider;

// Module icons in the v14 style (accent outline, details in currentColor, secondary parts at 40 %).
return [
    'module-commerce' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:ws_commerce/Resources/Public/Icons/module-commerce.svg',
    ],
    'module-commerce-products' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:ws_commerce/Resources/Public/Icons/module-commerce-products.svg',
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
